<?php

namespace App\Controller;

use App\Billetterie\Billetterie;
use App\Entity\Direct;
use App\Entity\Evenement;
use App\Live\LiveSettings;
use App\Live\TickAfrica;
use App\Programme\Programme;
use App\Repository\LiveCodeRepository;
use App\Site\DateFr;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Gestion des directs et des séances à la demande : ajout, configuration, ouverture de
 * l'accès, masquage, suppression.
 */
#[Route('/admin/directs')]
final class AdminDirectController extends AbstractController
{
    use AdminPageTrait;

    private const CASES = ['accesOuvert', 'filigrane', 'publie', 'habillage', 'enregistree', 'aLaDemande'];

    public function __construct(
        private readonly Programme $programme,
        private readonly TickAfrica $tickAfrica,
        private readonly LiveCodeRepository $codes,
        private readonly EntityManagerInterface $em,
        private readonly Billetterie $billetterie,
    ) {
    }

    #[Route('', name: 'app_admin_directs', methods: ['GET'])]
    public function index(): Response
    {
        $now = new \DateTimeImmutable();

        return $this->page($this->render('admin/directs/index.html.twig', [
            'actuel' => $this->programme->directActuel($now),
            'lignes' => array_map(fn (Direct $d): array => [
                'd' => $d,
                'phase' => $d->phase($now),
                'stats' => $this->codes->stats($now->modify('-90 seconds'), $d),
                'acces' => Direct::TERMINE === $d->phase($now) ? null : $this->billetterie->accesDirect($d),
            ], array_reverse($this->programme->tousDirects())),
        ]));
    }

    /** Nouveau direct, pour une séance (?evenement=) ou non, ou séance à la demande (?demande=1). */
    #[Route('/nouveau', name: 'app_admin_direct_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request): Response
    {
        $evenement = $this->em->find(Evenement::class, $request->query->getInt('evenement'));
        $debut = $evenement?->debut() ?? new \DateTimeImmutable('+7 days 13:00', DateFr::zone());
        $direct = new Direct($debut->modify('-30 minutes'), ($evenement?->fin() ?? $debut->modify('+2 hours'))->modify('+1 hour'));
        $direct->evenement = $evenement;
        $direct->titre = $evenement?->titre ?? $direct->titre;

        if ($request->query->getBoolean('demande')) {
            // Proposée dès maintenant, à lancer dans les 30 jours
            $maintenant = new \DateTimeImmutable('now', DateFr::zone());
            $direct = new Direct($maintenant, $maintenant->modify('+30 days'));
            $direct->aLaDemande = true;
        }

        return $this->formulaire($request, $direct);
    }

    #[Route('/{id}', name: 'app_admin_direct', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(int $id, Request $request): Response
    {
        return $this->formulaire($request, $this->direct($id));
    }

    /** Ouvre ou ferme l'accès à tous les billets d'un coup. */
    #[Route('/{id}/acces', name: 'app_admin_direct_acces', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function acces(int $id, Request $request): Response
    {
        $direct = $this->direct($id);
        if ($this->csrfOk($request)) {
            $direct->accesOuvert = !$direct->accesOuvert;
            $this->em->flush();
            $this->addFlash('admin_ok', $direct->accesOuvert ? 'L\'accès au direct est ouvert.' : 'L\'accès au direct est fermé à tous les billets.');
        }

        return $this->redirectToRoute('app_admin_directs');
    }

    #[Route('/{id}/publier', name: 'app_admin_direct_publier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function publier(int $id, Request $request): Response
    {
        $direct = $this->direct($id);
        if ($this->csrfOk($request)) {
            $conflit = $direct->publie ? null : $this->conflit($direct, $direct->ouverture(), $direct->fin(), $direct->aLaDemande);
            if (null !== $conflit) {
                $this->addFlash('admin_error', $conflit);
            } else {
                $direct->publie = !$direct->publie;
                $this->em->flush();
                $this->addFlash('admin_ok', $direct->publie ? 'Le direct est affiché sur le site.' : 'Le direct n\'est plus affiché sur le site.');
            }
        }

        return $this->redirectToRoute('app_admin_directs');
    }

    #[Route('/{id}/supprimer', name: 'app_admin_direct_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(int $id, Request $request): Response
    {
        $direct = $this->direct($id);
        if ($this->csrfOk($request)) {
            if ($this->codes->countFor($direct) > 0) {
                $this->addFlash('admin_error', 'Des billets ont été validés pour ce direct : il ne peut plus être supprimé. Masquez-le.');
            } else {
                $this->em->remove($direct);
                $this->em->flush();
                $this->addFlash('admin_ok', 'Direct supprimé.');
            }
        }

        return $this->redirectToRoute('app_admin_directs');
    }

    private function formulaire(Request $request, Direct $direct): Response
    {
        $erreurs = [];
        $form = [
            'titre' => $direct->titre,
            'youtube' => $direct->youtube,
            'enregistree' => $direct->enregistree,
            'lancement' => $direct->lancementHeure,
            'ouverture' => $direct->ouverture()->format('Y-m-d\TH:i'),
            'fin' => $direct->fin()->format('Y-m-d\TH:i'),
            'evenement' => (string) $direct->evenement?->getId(),
            'event' => $direct->tickafricaEventId,
            'accesOuvert' => $direct->accesOuvert,
            'filigrane' => $direct->filigrane,
            'publie' => $direct->publie,
            'habillage' => $direct->habillage,
            'aLaDemande' => $direct->aLaDemande,
            'duree' => (string) $direct->habillageDuree,
        ];

        if ($request->isMethod('POST')) {
            foreach (['titre', 'youtube', 'ouverture', 'fin', 'evenement', 'event', 'lancement', 'duree'] as $champ) {
                $form[$champ] = self::texte($request, $champ);
            }
            foreach (self::CASES as $champ) {
                $form[$champ] = $request->request->getBoolean($champ);
            }
            $erreurs = $this->csrfOk($request) ? $this->controler($direct, $form) : ['Session expirée. Réessayez.'];

            if ([] === $erreurs) {
                $nouveau = null === $direct->getId();
                $direct->titre = $form['titre'] ?: LiveSettings::DEFAULT_TITLE;
                $direct->youtube = LiveSettings::extractVideoId($form['youtube']);
                $direct->lancementHeure = $form['enregistree'] ? $form['lancement'] : '';
                $direct->setFenetre(DateFr::saisie($form['ouverture']), DateFr::saisie($form['fin']));
                $direct->evenement = $this->em->find(Evenement::class, (int) $form['evenement']);
                $direct->tickafricaEventId = LiveSettings::normalizeUuid($form['event']);
                $direct->habillageDuree = (int) $form['duree'];
                foreach (self::CASES as $champ) {
                    $direct->$champ = $form[$champ];
                }
                if ($direct->aLaDemande) {
                    // Ni séance en salle ni heure de diffusion : chacun regarde quand il veut
                    [$direct->evenement, $direct->enregistree, $direct->lancementHeure] = [null, false, ''];
                }
                $this->em->persist($direct);
                $this->em->flush();
                $fait = $nouveau ? 'ajouté' : 'enregistré';
                $this->addFlash('admin_ok', $direct->aLaDemande ? 'Séance à la demande '.$fait.'e.' : 'Direct '.$fait.'.');

                return $this->redirectToRoute('app_admin_directs');
            }
        }

        return $this->page($this->render('admin/directs/form.html.twig', [
            'direct' => $direct,
            'form' => $form,
            'erreurs' => $erreurs,
            'evenements' => array_reverse($this->programme->tousEvenements()),
            'tickafrica_events' => $this->tickAfrica->eventChoices(),
        ], new Response(status: [] === $erreurs ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)));
    }

    /**
     * @param array<string, string|bool> $form
     *
     * @return list<string>
     */
    private function controler(Direct $direct, array $form): array
    {
        $erreurs = [];
        if (mb_strlen($form['titre']) > 120) {
            $erreurs[] = 'Le titre ne doit pas dépasser 120 caractères.';
        }
        if ('' !== $form['youtube'] && '' === LiveSettings::extractVideoId($form['youtube'])) {
            $erreurs[] = 'Le lien ou l\'identifiant YouTube n\'est pas reconnu (attendu : lien youtube.com/watch?v=…, youtu.be/… ou identifiant de 11 caractères).';
        }
        if ('' !== $form['event'] && '' === LiveSettings::normalizeUuid($form['event'])) {
            $erreurs[] = 'L\'identifiant de l\'événement Tick Africa doit être un UUID (ex. 9a8b7c6d-5e4f-3a2b-1c0d-9e8f7a6b5c4d).';
        }
        if ('' !== $form['evenement'] && null === $this->em->find(Evenement::class, (int) $form['evenement'])) {
            $erreurs[] = 'Cette séance n\'existe plus : choisissez-en une autre.';
        }

        $duree = filter_var($form['duree'], \FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 300]]);
        if (false === $duree) {
            $erreurs[] = 'La durée d\'un passage de l\'habillage doit être comprise entre 10 et 300 secondes.';
        }

        $ouverture = DateFr::saisie($form['ouverture']);
        $fin = DateFr::saisie($form['fin']);
        if (null === $ouverture || null === $fin) {
            $erreurs[] = 'Les dates d\'ouverture et de fin sont obligatoires.';
        } elseif ($fin <= $ouverture) {
            $erreurs[] = 'La fin du direct doit être après son ouverture.';
        } elseif ($form['publie'] && null !== $conflit = $this->conflit($direct, $ouverture, $fin, (bool) $form['aLaDemande'])) {
            $erreurs[] = $conflit;
        }

        // Un billet de direct ne doit pas ouvrir une rediffusion, ni l'inverse
        if (null !== $direct->getId() && $form['aLaDemande'] !== $direct->aLaDemande && $this->codes->countFor($direct) > 0) {
            $erreurs[] = 'Des billets ont déjà été validés : le type (direct ou à la demande) ne peut plus changer. Ajoutez une nouvelle diffusion.';
        }
        $event = LiveSettings::normalizeUuid($form['event']);
        foreach ('' === $event ? [] : $this->programme->tousDirects() as $autre) {
            if ($autre !== $direct && ($form['aLaDemande'] || $autre->aLaDemande) && $autre->tickafricaEventId === $event) {
                $erreurs[] = sprintf('Cet événement Tick Africa ouvre déjà « %s ». Une séance à la demande doit avoir son propre événement.', $autre->titre);
                break;
            }
        }

        if (!$form['aLaDemande'] && $form['enregistree'] && '' !== $form['lancement']) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $form['lancement'])) {
                $erreurs[] = 'L\'heure de lancement de la vidéo n\'est pas valide.';
            } elseif (null !== $ouverture && null !== $fin && $fin > $ouverture
                && (new Direct($ouverture, $fin))->aLHeure($form['lancement']) >= $fin) {
                $erreurs[] = 'Le lancement de la vidéo doit tomber entre l\'ouverture et la fin du direct.';
            }
        }

        return $erreurs;
    }

    /** La page /live ne présente qu'un direct à la fois : deux directs publiés ne se chevauchent pas. */
    private function conflit(Direct $direct, \DateTimeImmutable $ouverture, \DateTimeImmutable $fin, bool $aLaDemande): ?string
    {
        // Les séances à la demande ont leur propre page : elles cohabitent avec tout
        if ($aLaDemande) {
            return null;
        }
        $essai = new Direct($ouverture, $fin);
        foreach ($this->programme->tousDirects() as $autre) {
            if ($autre !== $direct && $autre->publie && !$autre->aLaDemande && $essai->chevauche($autre)) {
                return sprintf('Ce direct chevauche « %s » (du %s au %s) : un seul direct à la fois.', $autre->titre, $autre->ouverture()->format('d/m/Y H\hi'), $autre->fin()->format('d/m/Y H\hi'));
            }
        }

        return null;
    }

    private function direct(int $id): Direct
    {
        return $this->em->find(Direct::class, $id) ?? throw $this->createNotFoundException();
    }
}
