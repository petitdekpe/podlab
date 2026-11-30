<?php

namespace App\Controller;

use App\Entity\Direct;
use App\Entity\LiveCode;
use App\Live\LiveCodes;
use App\Live\LiveSessions;
use App\Live\SuperCode;
use App\Live\TickAfricaUnavailable;
use App\Live\TicketVerdict;
use App\Programme\Programme;
use App\Site\DateFr;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Visionnage à la demande, ouvert avec un code de billet Tick Africa (ou le supercode).
 *
 * Le spectateur lance sa séance quand il veut pendant la période de l'offre. Elle reste
 * alors valable 24 h, avec la pause pour seule commande de lecture : la position est
 * gardée sur le billet, elle ne recule pas et ne saute pas en avant, même après un
 * rechargement ou un changement d'appareil. Vue jusqu'au bout, la séance est finie.
 *
 * Comme pour le direct, l'identifiant YouTube n'est jamais dans le HTML : /flux ne le
 * donne qu'à une séance lancée et encore valable (le supercode y accède à tout moment).
 */
#[Route('/a-la-demande')]
final class DemandeController extends AbstractController
{
    private const CSRF_ID = 'demande';

    public function __construct(
        private readonly Programme $programme,
        private readonly LiveCodes $codes,
        private readonly LiveSessions $sessions,
        private readonly SuperCode $superCode,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** La seule séance du moment, ou la liste s'il y en a plusieurs. */
    #[Route('', name: 'app_demande', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $offres = array_values(array_filter(
            $this->programme->aLaDemande(),
            fn (Direct $d): bool => $this->seancesEnCoursPossibles($d) || $request->getSession()->has($this->sessionKey($d)),
        ));

        if (1 === \count($offres)) {
            return $this->redirectToRoute('app_demande_seance', ['id' => $offres[0]->getId()]);
        }

        return $this->noStore($this->render('demande/index.html.twig', ['etat' => [] === $offres ? 'aucun' : 'liste', 'offres' => $offres, 'offre' => null]));
    }

    #[Route('/{id}', name: 'app_demande_seance', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function seance(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $viewer = $this->viewer($request, $offre);
        $code = $viewer['code'];
        $phase = $offre->phase();
        $lancee = null !== $code?->getSeanceLanceeAt();

        // Offre close : sur un nouvel appareil, le code reste demandé tant qu'une séance lancée peut courir
        $close = Direct::TERMINE === $phase && !$lancee && (null !== $code || !$this->seancesEnCoursPossibles($offre));

        $etat = match (true) {
            $viewer['super'] => 'lecture',
            null !== $code?->getSeanceTermineeAt() => 'vue',
            true === $code?->isSeanceExpiree() => 'expiree',
            $close => 'cloturee',
            !$offre->accesOuvert => 'ferme',
            null === $code => 'verrouille',
            $viewer['replaced'] => 'remplace',   // billet repris sur un autre appareil
            $lancee => 'lecture',
            Direct::AVANT === $phase => 'attente',
            default => 'prete',
        };

        return $this->noStore($this->render('demande/index.html.twig', [
            'etat' => $etat,
            'offre' => $offre,
            'offres' => [],
            'offre_close' => Direct::TERMINE === $phase,
            'opens_label' => DateFr::complet($offre->ouverture()),
            'fin_label' => DateFr::complet($offre->fin()),
            'expire_at' => $code?->seanceExpireAt(),
            'expire_label' => null === $code?->seanceExpireAt() ? null : DateFr::complet($code->seanceExpireAt()),
            'reprise' => ($code?->getPosition() ?? 0) > 0,
            'watermark' => $viewer['super'] ? 'Superadmin' : ($offre->filigrane && $code ? 'Billet '.$code->getCode() : null),
            'is_super' => $viewer['super'],
            'connecte' => $viewer['super'] || $viewer['valid'],
        ]));
    }

    #[Route('/{id}/acces', name: 'app_demande_acces', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function access(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $retour = $this->redirectToRoute('app_demande_seance', ['id' => $id]);
        // Même compteur que le direct : changer de page ne redonne pas d'essais
        $ip = 'live:'.($request->getClientIp() ?? 'inconnue');

        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('demande_error', 'Session expirée. Réessayez.');

            return $retour;
        }

        if ($this->sessions->isThrottled($ip)) {
            $this->addFlash('demande_error', 'Trop d\'essais. Patientez quelques minutes avant de réessayer.');

            return $retour;
        }

        $input = LiveCodes::clean((string) $request->request->get('code'));

        // Supercode
        if ($this->superCode->verify(SuperCode::normalize($input))) {
            $this->sessions->clearFailures($ip);
            $session = $request->getSession();
            $session->migrate(true);
            $session->set($this->sessionKey($offre), ['type' => 'super', 'fp' => $this->superCode->fingerprint()]);

            return $retour;
        }

        if ('' === $input || !$offre->accesOuvert) {
            return $retour;
        }

        // Billet déjà validé sur ce site : pas de nouvel appel à Tick Africa
        $code = $this->codes->find($offre, LiveCodes::key($input));

        if (null === $code) {
            // Offre close : on ne consomme pas de billet chez Tick Africa
            if (Direct::TERMINE === $offre->phase()) {
                $this->addFlash('demande_error', 'La période pour lancer une séance est terminée : seules les séances déjà lancées restent accessibles.');

                return $retour;
            }

            try {
                $result = $this->codes->redeem($offre, $input);
            } catch (TickAfricaUnavailable) {
                $this->addFlash('demande_error', 'La vérification des billets est momentanément indisponible. Réessayez dans un instant.');

                return $retour;
            }

            if ($result instanceof TicketVerdict) {
                if ('too_early' !== $result->reason) {
                    $this->sessions->registerFailure($ip);
                }
                $this->addFlash('demande_error', $result->publicMessage());

                return $retour;
            }

            $code = $result;
        }

        if ($code->isRevoked()) {
            $this->sessions->registerFailure($ip);
            $this->addFlash('demande_error', 'Ce code n\'est plus valide. Contactez les organisateurs.');

            return $retour;
        }

        $this->sessions->clearFailures($ip);
        $this->startTicketSession($request, $offre, $code);

        return $retour;
    }

    /** Lance la séance : les 24 h commencent ici, sur un clic du spectateur et non à la saisie du code. */
    #[Route('/{id}/lancer', name: 'app_demande_lancer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function lancer(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $viewer = $this->viewer($request, $offre);

        if ($this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))
            && $viewer['valid'] && null !== $viewer['code']
            && $offre->accesOuvert && '' !== $offre->youtube && Direct::EN_COURS === $offre->phase()) {
            $viewer['code']->lancerSeance(new \DateTimeImmutable());
            $this->em->flush();
        }

        return $this->redirectToRoute('app_demande_seance', ['id' => $id]);
    }

    /** Reprend la main sur ce billet (après qu'il a été utilisé sur un autre appareil). */
    #[Route('/{id}/reprendre', name: 'app_demande_reprendre', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function resume(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $code = $this->viewer($request, $offre)['code'];

        if ($this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token')) && null !== $code) {
            $this->startTicketSession($request, $offre, $code);
        }

        return $this->redirectToRoute('app_demande_seance', ['id' => $id]);
    }

    #[Route('/{id}/sortie', name: 'app_demande_sortie', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function logout(int $id, Request $request): Response
    {
        $offre = $this->offre($id);

        if ($this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $viewer = $this->viewer($request, $offre);
            if ($viewer['valid'] && null !== $viewer['code'] && null !== $viewer['token']) {
                $this->sessions->release($viewer['code'], $viewer['token']);
            }
            $request->getSession()->remove($this->sessionKey($offre));
        }

        return $this->redirectToRoute('app_demande_seance', ['id' => $id]);
    }

    /** Identifiant de la vidéo et point de reprise : séance lancée et valable (ou supercode). */
    #[Route('/{id}/flux', name: 'app_demande_flux', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function flux(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $viewer = $this->viewer($request, $offre);

        if ($error = $this->guard($request, $offre, $viewer)) {
            return $error;
        }

        if ('' === $offre->youtube) {
            return $this->noStore(new JsonResponse(['error' => 'non_configure'], Response::HTTP_SERVICE_UNAVAILABLE));
        }

        return $this->noStore(new JsonResponse(['videoId' => $offre->youtube] + $this->etatLecture($offre, $viewer['code'])));
    }

    /** Relevé de position, qui sert aussi de signal de présence. */
    #[Route('/{id}/suivi', name: 'app_demande_suivi', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function suivi(int $id, Request $request): Response
    {
        $offre = $this->offre($id);
        $viewer = $this->viewer($request, $offre);

        if ($error = $this->guard($request, $offre, $viewer)) {
            return $error;
        }

        $code = $viewer['code'];
        if (null !== $code) {
            $now = new \DateTimeImmutable();
            $code->avancer($request->request->getInt('position'), $now);
            $code->setLastSeenAt($now);
            if ($request->request->getBoolean('fin')) {
                $code->terminerSeance($now);
            }
            $this->em->flush();
        }

        return $this->noStore(new JsonResponse($this->etatLecture($offre, $code)));
    }

    // ---------------------------------------------------------------------

    /**
     * Position de reprise (secondes), durée d'un passage de l'habillage (ms, 0 : aucun), et
     * heure du serveur avec l'expiration (ms) : le lecteur ne se fie pas à l'horloge de
     * l'appareil. Le supercode (sans billet) n'a ni position gardée ni expiration.
     *
     * @return array{position: int, passage: int, maintenant: int, expire: ?int}
     */
    private function etatLecture(Direct $offre, ?LiveCode $code): array
    {
        $expire = $code?->seanceExpireAt();

        return [
            'position' => $code?->getPosition() ?? 0,
            'passage' => $offre->habillage ? $offre->habillageDuree * 1000 : 0,
            'maintenant' => (int) (microtime(true) * 1000),
            'expire' => null === $expire ? null : $expire->getTimestamp() * 1000,
        ];
    }

    /**
     * @param array{super: bool, valid: bool, replaced: bool, code: ?LiveCode, token: ?string} $viewer
     */
    private function guard(Request $request, Direct $offre, array $viewer): ?Response
    {
        $refus = fn (string $motif, int $statut): Response => $this->noStore(new JsonResponse(['error' => $motif], $statut));

        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return $refus('csrf', Response::HTTP_FORBIDDEN);
        }

        if ($viewer['super']) {
            return null;
        }

        // L'identité est vérifiée en premier : on ne révèle rien à quelqu'un qui n'a pas de billet
        $code = $viewer['code'];
        if (null === $code) {
            return $refus('non_autorise', Response::HTTP_UNAUTHORIZED);
        }

        return match (true) {
            null !== $code->getSeanceTermineeAt(), $code->isSeanceExpiree() => $refus('termine', Response::HTTP_GONE),
            !$offre->accesOuvert => $refus('ferme', Response::HTTP_LOCKED),
            !$viewer['valid'] => $refus('remplace', Response::HTTP_CONFLICT),
            null === $code->getSeanceLanceeAt() => $refus('pas_lancee', Response::HTTP_FORBIDDEN),
            default => null,
        };
    }

    /**
     * Qui est derrière cette session, pour cette séance ?
     *
     * @return array{super: bool, valid: bool, replaced: bool, code: ?LiveCode, token: ?string}
     */
    private function viewer(Request $request, Direct $offre): array
    {
        $none = ['super' => false, 'valid' => false, 'replaced' => false, 'code' => null, 'token' => null];
        $data = $request->getSession()->get($this->sessionKey($offre));

        if (!\is_array($data)) {
            return $none;
        }

        if (($data['type'] ?? null) === 'super') {
            $ok = $this->superCode->isConfigured() && hash_equals($this->superCode->fingerprint(), (string) ($data['fp'] ?? ''));

            return ['super' => $ok] + $none;
        }

        if (!isset($data['code'], $data['token'])) {
            return $none;
        }

        $code = $this->codes->find($offre, (string) $data['code']);

        if (null === $code || $code->isRevoked()) {
            return $none;
        }

        $valid = $this->sessions->isCurrent($code, (string) $data['token']);

        return ['super' => false, 'valid' => $valid, 'replaced' => !$valid, 'code' => $code, 'token' => (string) $data['token']];
    }

    private function startTicketSession(Request $request, Direct $offre, LiveCode $code): void
    {
        $session = $request->getSession();
        $session->migrate(true); // nouvel identifiant de session à la connexion
        $session->set($this->sessionKey($offre), [
            'type' => 'ticket',
            'code' => $code->getCode(),
            'token' => $this->sessions->claim($code),
        ]);
    }

    /** Une entrée par séance : un billet du direct et un billet à la demande coexistent. */
    private function sessionKey(Direct $offre): string
    {
        return 'demande_ticket_'.$offre->getId();
    }

    /** Une séance lancée juste avant la fin de l'offre dure encore jusqu'à 24 h après. */
    private function seancesEnCoursPossibles(Direct $offre): bool
    {
        return new \DateTimeImmutable() < $offre->fin()->modify(sprintf('+%d seconds', Direct::DUREE_SEANCE));
    }

    private function offre(int $id): Direct
    {
        $offre = $this->em->find(Direct::class, $id);

        return null !== $offre && $offre->aLaDemande && $offre->publie ? $offre : throw $this->createNotFoundException();
    }

    private function noStore(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
