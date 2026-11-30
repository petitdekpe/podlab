<?php

namespace App\Controller;

use App\Billetterie\AccesDirect;
use App\Billetterie\Billetterie;
use App\Billetterie\Commande;
use App\Billetterie\Seance;
use App\Entity\Direct;
use App\Live\LiveSettings;
use App\Live\TickAfrica;
use App\Live\TickAfricaUnavailable;
use App\Programme\Programme;
use App\Site\Affiche;
use App\Site\DateFr;
use App\Site\PhotosLieux;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class HomeController extends AbstractController
{
    private const CSRF_ID = 'billetterie';
    private const SESSION_ORDER = 'billetterie_commande';

    public function __construct(
        private readonly LiveSettings $settings,
        private readonly Billetterie $billetterie,
        private readonly TickAfrica $tickAfrica,
        private readonly Affiche $affiche,
        private readonly Programme $programme,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $commande = new Commande();

        // Lien direct vers une séance : /?seance=wologuede-28#reservation
        $seance = $this->billetterie->offres()[(string) $request->query->get('seance')] ?? null;
        if (null !== $seance && 1 === \count($seance->tarifsEnVente())) {
            $commande->billet = $seance->key.'|'.$seance->tarifsEnVente()[0]->id;
        }

        return $this->page($commande);
    }

    #[Route('/billetterie', name: 'app_billetterie_commande', methods: ['POST'])]
    public function commander(Request $request): Response
    {
        $commande = Commande::fromRequest($request);

        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $commande->errors['form'] = 'La page a expiré. Vérifiez vos informations et validez à nouveau.';

            return $this->page($commande, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $offres = $this->billetterie->offres();
        if (!$commande->validate($offres)) {
            return $this->page($commande, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $seance = $offres[$commande->seanceKey()];
        $tarif = $seance->tarif($commande->tarifId());

        $retour = $this->returnUrl();
        try {
            try {
                $paiement = $this->billetterie->commander($commande, $retour);
            } catch (TickAfricaUnavailable $e) {
                // Clé déjà utilisée avec d'autres données (l'acheteur a corrigé sa saisie après
                // une première tentative sans réponse) : c'est une nouvelle commande, nouvelle clé
                if ('IDEMPOTENCY_KEY_REUSED' !== $e->apiError) {
                    throw $e;
                }
                $commande->idempotencyKey = Commande::newKey();
                $paiement = $this->billetterie->commander($commande, $retour);
            }
        } catch (TickAfricaUnavailable $e) {
            $this->billetterie->recordFailure($e, $commande->seanceKey(), $retour);
            $commande->errors = Billetterie::fieldErrors($e);
            $commande->errors['form'] = Billetterie::message($e);
            // Refus métier : la prochaine tentative est une nouvelle commande.
            // Panne réseau : on garde la clé, Tick Africa rendra le paiement déjà ouvert s'il existe.
            if ('' !== $e->apiError) {
                $commande->idempotencyKey = Commande::newKey();
            }

            return $this->page($commande, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $request->getSession()->set(self::SESSION_ORDER, [
            'order_id' => $paiement['order_id'],
            'seance' => $commande->seanceKey(),
            'email' => $commande->email,
            // Gardé à part : la page de remerciement reste juste même si le direct est fini
            'direct' => $seance instanceof AccesDirect,
            // Séance à la demande : son identifiant, pour mener à sa page
            'demande' => $seance instanceof AccesDirect && $seance->direct->aLaDemande ? $seance->direct->getId() : null,
            // Mesure d'audience et pixel Meta : aucune donnée sur l'acheteur
            'achat' => [
                'currency' => 'XOF',
                // Montant à payer selon Tick Africa (code promo déduit), sinon plein tarif
                'value' => $paiement['amount'] ?? $tarif->price * $commande->quantity,
                'items' => [$seance->article($tarif) + ['quantity' => $commande->quantity]],
            ],
        ]);

        // Le paiement se déroule chez Tick Africa, qui renvoie ensuite vers /billetterie/merci
        return new RedirectResponse($paiement['payment_url'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/billetterie/merci', name: 'app_billetterie_merci', methods: ['GET'])]
    public function merci(Request $request): Response
    {
        $derniere = $request->getSession()->get(self::SESSION_ORDER);
        $offre = \is_array($derniere) ? ($this->billetterie->offres()[$derniere['seance'] ?? ''] ?? null) : null;
        $direct = \is_array($derniere) && ($derniere['direct'] ?? false);
        $seance = $offre instanceof Seance ? $offre : null;

        // pending/processing : paiement pas encore confirmé ; validated : billets émis ; cancelled : non abouti
        $statut = null;
        if (\is_array($derniere) && '' !== ($derniere['order_id'] ?? '')) {
            try {
                $statut = (string) ($this->tickAfrica->order($derniere['order_id'])['status'] ?? '') ?: null;
            } catch (TickAfricaUnavailable) {
                // clé sans la portée orders:read, ou Tick Africa injoignable : message générique
            }
        }

        // Lieu de la séance réservée ; si la commande n'est pas retrouvée (autre appareil), ceux des séances à venir
        $lieux = [];
        $reservees = match (true) {
            $direct => [], // rien à rejoindre sur place
            null !== $seance => [$seance],
            default => array_filter($this->billetterie->seances(), static fn (Seance $s): bool => $s->aVenir()),
        };
        foreach ($reservees as $s) {
            if ('' !== $s->salle['maps']) {
                $lieux[$s->salle['name']] = $s->salle['maps'];
            }
        }

        // Pixel Meta : visiter cette page vaut un achat, quel que soit l'état du paiement.
        // Une seule fois : par commande (même identifiant = un seul achat) ; sans commande
        // retrouvée, à la première lecture seulement (la page se relit seule toutes les 5 s).
        $commandeId = \is_array($derniere) ? (string) ($derniere['order_id'] ?? '') : '';
        $achatPub = null;
        if (!$this->tickAfrica->isTestMode() && ('' !== $commandeId || 0 === $request->query->getInt('n'))) {
            $achatPub = ('' !== $commandeId ? ['transaction_id' => $commandeId] : [])
                + ($derniere['achat'] ?? ['currency' => 'XOF', 'value' => 0, 'items' => []]);
        }

        $response = $this->render('home/merci.html.twig', [
            'achat_pub' => $achatPub,
            'statut' => $statut,
            'seance' => $seance,
            'acces_direct' => $direct,
            'demande' => \is_array($derniere) ? ($derniere['demande'] ?? null) : null,
            'quand_direct' => $offre instanceof AccesDirect && !$offre->direct->aLaDemande ? $offre->jour().' · '.$offre->direct->horaire() : null,
            'limite_demande' => $offre instanceof AccesDirect && $offre->direct->aLaDemande ? DateFr::complet($offre->direct->fin()) : null,
            'lieux' => $lieux,
            'email' => \is_array($derniere) ? ($derniere['email'] ?? null) : null,
            'relance' => \in_array($statut, ['pending', 'processing'], true) && $request->query->getInt('n') < 6,
            'n' => $request->query->getInt('n') + 1,
            // Achat compté seulement si le paiement est confirmé, jamais avec une clé de test
            'achat' => 'validated' === $statut && isset($derniere['achat']) && !$this->tickAfrica->isTestMode()
                ? ['transaction_id' => $derniere['order_id']] + $derniere['achat']
                : null,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /** Affiche envoyée depuis /admin. L'adresse change avec l'image (?v=) : cache long sans risque. */
    #[Route('/affiche.jpg', name: 'app_affiche', methods: ['GET'])]
    public function affiche(): Response
    {
        return $this->image($this->affiche->fichier() ?? throw $this->createNotFoundException());
    }

    /** Photo d'un lieu envoyée depuis /admin. Chaque photo a son adresse : cache long sans risque. */
    #[Route('/lieux/{fichier}', name: 'app_lieu_photo', requirements: ['fichier' => PhotosLieux::MOTIF], methods: ['GET'])]
    public function photoLieu(string $fichier, PhotosLieux $photos): Response
    {
        return $this->image($photos->fichier($fichier) ?? throw $this->createNotFoundException());
    }

    private function image(string $fichier): Response
    {
        $response = new BinaryFileResponse($fichier, headers: ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->setImmutable();

        return $response;
    }

    /**
     * Texte de /admin, ou texte d'origine si la base est indisponible.
     *
     * @param \Closure(): string $lire
     */
    private function texteLieux(\Closure $lire, string $defaut): string
    {
        try {
            return $lire();
        } catch (\Throwable) {
            return $defaut;
        }
    }

    /**
     * Où Tick Africa renvoie l'acheteur après paiement. Doit être IDENTIQUE à une URL
     * enregistrée sur la clé : celle saisie dans /admin, sinon /billetterie/merci en https.
     */
    private function returnUrl(): string
    {
        try {
            $url = $this->settings->returnUrl();
        } catch (\Throwable) {
            $url = '';
        }

        return '' !== $url ? $url : LiveSettings::defaultReturnUrl($this->generateUrl('app_billetterie_merci', [], UrlGeneratorInterface::ABSOLUTE_URL));
    }

    private function page(Commande $commande, int $status = Response::HTTP_OK): Response
    {
        $now = new \DateTimeImmutable();
        $seances = $this->billetterie->seances();
        $prochaine = $this->billetterie->prochaine();
        $directs = $this->programme->directsAVenir($now);
        $acces = $this->billetterie->acces();
        $accesEnVente = array_values(array_filter($acces, static fn (AccesDirect $a): bool => $a->onSale()));
        $enVente = array_filter($seances, static fn (Seance $s): bool => $s->onSale());
        $aVenir = array_filter($seances, static fn (Seance $s): bool => $s->aVenir());
        // Plus de place en salle : l'accès au direct, seul billet restant, est présélectionné
        if ('' === $commande->billet && [] === $enVente && 1 === \count($accesEnVente) && 1 === \count($accesEnVente[0]->tarifsEnVente())) {
            $commande->billet = $accesEnVente[0]->key.'|'.$accesEnVente[0]->tarifsEnVente()[0]->id;
        }
        $dates = static fn (array $liste): string => DateFr::liste(array_map(static fn (Seance $s): \DateTimeImmutable => $s->startsAt, $liste));

        $salles = [];
        foreach ($seances as $seance) {
            $salles[$seance->salle['name']]['lieu'] = $seance->evenement->lieu;
            $salles[$seance->salle['name']]['seances'][] = $seance;
        }

        $response = $this->render('home/index.html.twig', [
            'seances' => $seances,
            'a_venir' => $aVenir,
            'dates_a_venir' => $dates($aVenir),
            'dates_en_vente' => $dates($enVente),
            'salles' => $salles,
            'lieux_titre' => $this->texteLieux(fn (): string => $this->settings->lieuxTitre(), LiveSettings::LIEUX_TITRE),
            'lieux_phrase' => $this->texteLieux(fn (): string => $this->settings->lieuxPhrase(), LiveSettings::LIEUX_PHRASE),
            'affiche' => $this->affiche->personnalisee(),
            // Spectacle à l'affiche : celui de la prochaine séance, sinon de la dernière
            'vedette' => $prochaine ?? (array_values($seances)[\count($seances) - 1] ?? null),
            'prochaine' => $prochaine,
            'en_vente' => [] !== $enVente,
            // Accès aux directs, vendus par le même formulaire que les places
            'acces' => $acces,
            'acces_en_vente' => [] !== $accesEnVente,
            // Les règles et les annonces diffèrent entre un direct et une séance à la demande
            'direct_en_vente' => [] !== array_filter($accesEnVente, static fn (AccesDirect $a): bool => !$a->direct->aLaDemande),
            'demande_en_vente' => [] !== array_filter($accesEnVente, static fn (AccesDirect $a): bool => $a->direct->aLaDemande),
            'complet_partout' => [] !== $seances && [] === array_filter($seances, static fn (Seance $s): bool => !$s->soldOut()),
            'decompte' => $this->decompte($prochaine?->startsAt ?? $now),
            'commande' => $commande,
            'csrf_id' => self::CSRF_ID,
            'directs' => $directs,
            // Pendant le direct, un bandeau mène à /live (la billetterie des séances reste accessible)
            'direct_en_cours' => array_values(array_filter($directs, static fn (Direct $d): bool => !$d->aLaDemande && Direct::EN_COURS === $d->phase($now)))[0] ?? null,
        ], new Response(status: $status));

        // Places restantes en temps réel : pas de cache navigateur ni intermédiaire
        $response->setPrivate();
        $response->setMaxAge(0);

        return $response;
    }

    /**
     * Server-side initial value of the countdown, so the page renders
     * correctly before (or without) JavaScript.
     *
     * @return array{ended: bool, d: string, h: string, m: string, s: string}
     */
    private function decompte(\DateTimeImmutable $debut): array
    {
        $sec = max(0, $debut->getTimestamp() - time());
        $pad = static fn (int $n): string => str_pad((string) $n, 2, '0', \STR_PAD_LEFT);

        return [
            'ended' => 0 === $sec,
            'd' => $pad(intdiv($sec, 86400)),
            'h' => $pad(intdiv($sec % 86400, 3600)),
            'm' => $pad(intdiv($sec % 3600, 60)),
            's' => $pad($sec % 60),
        ];
    }
}
