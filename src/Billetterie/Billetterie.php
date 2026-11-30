<?php

namespace App\Billetterie;

use App\Entity\Direct;
use App\Entity\Evenement;
use App\Live\TickAfrica;
use App\Live\TickAfricaUnavailable;
use App\Programme\Programme;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Billetterie des séances en salle, vendue par l'API Organisateur de Tick Africa.
 *
 * Dates et salles viennent du Programme (géré dans /admin) ; tarifs, prix et places
 * restantes sont lus chez Tick Africa (GET /events/{id}, gardé 30 s en cache). Si
 * Tick Africa ne répond pas, on affiche le dernier relevé connu plutôt qu'une page vide.
 *
 * Chaque évènement est relié à un événement Tick Africa, et peut n'en retenir que
 * certains billets (deux séances dans un même événement).
 */
final class Billetterie implements ResetInterface
{
    private const FRESH_TTL = 30;
    private const RETRY_TTL = 10;
    private const LAST_GOOD_TTL = 86400 * 7;

    /** @var array<string, Seance>|null */
    private ?array $seances = null;
    /** @var array<string, AccesDirect>|null */
    private ?array $acces = null;

    public function __construct(
        private readonly TickAfrica $tickAfrica,
        private readonly Programme $programme,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Les séances, dans l'ordre chronologique, indexées par clé.
     *
     * @return array<string, Seance>
     */
    public function seances(): array
    {
        if (null !== $this->seances) {
            return $this->seances;
        }

        $directs = [];
        foreach ($this->programme->directsAVenir() as $direct) {
            if (null !== $direct->evenement && !$direct->aLaDemande) {
                $directs[$direct->evenement->getCle()] ??= $direct;
            }
        }

        $this->seances = [];
        foreach ($this->programme->evenements() as $evenement) {
            $this->seances[$evenement->getCle()] = $this->build($evenement, $directs[$evenement->getCle()] ?? null);
        }

        return $this->seances;
    }

    /**
     * Les accès aux directs à venir ou en cours et aux séances à la demande (vendus
     * jusqu'à leur fin), indexés par clé.
     *
     * @return array<string, AccesDirect>
     */
    public function acces(): array
    {
        if (null !== $this->acces) {
            return $this->acces;
        }

        $this->acces = [];
        foreach ($this->programme->directsAVenir() as $direct) {
            $acces = $this->accesDirect($direct);
            $this->acces[$acces->key] = $acces;
        }

        return $this->acces;
    }

    /**
     * Tout ce que le formulaire de réservation vend : séances en salle et accès aux directs.
     *
     * @return array<string, Seance|AccesDirect>
     */
    public function offres(): array
    {
        return $this->seances() + $this->acces();
    }

    /** État de la vente d'un direct, même masqué (pour l'administration). */
    public function accesDirect(Direct $direct): AccesDirect
    {
        if (Direct::TERMINE === $direct->phase()) {
            return new AccesDirect($direct, Seance::PASSEE, reason: 'passee');
        }
        [$status, $reason, $tarifs] = $this->vente($direct->tickafricaEventId, []);

        return new AccesDirect($direct, $status, $tarifs, $reason);
    }

    public function reset(): void
    {
        $this->seances = $this->acces = null;
    }

    /** État d'un évènement, même masqué (pour l'administration). */
    public function etat(Evenement $evenement): Seance
    {
        return $this->seances()[$evenement->getCle()] ?? $this->build($evenement, null);
    }

    /** Première séance encore à venir et en vente, sinon première à venir. */
    public function prochaine(): ?Seance
    {
        $now = new \DateTimeImmutable();
        $avenir = array_filter($this->seances(), static fn (Seance $s): bool => $s->startsAt > $now);

        foreach ($avenir as $seance) {
            if ($seance->onSale()) {
                return $seance;
            }
        }

        return array_values($avenir)[0] ?? null;
    }

    /**
     * Ouvre le paiement chez Tick Africa.
     *
     * @return array{order_id: string, payment_url: string, amount: int|null} amount : montant à payer, remise déduite
     *
     * @throws TickAfricaUnavailable
     */
    public function commander(Commande $commande, string $returnUrl): array
    {
        $seance = $this->offres()[$commande->seanceKey()];
        $data = $this->tickAfrica->createOrder($commande->toOrder($seance, $returnUrl), $commande->idempotencyKey);

        $url = (string) ($data['payment_url'] ?? '');
        if (!str_starts_with($url, 'https://')) {
            $this->logger->error('Tick Africa : lien de paiement absent ou invalide.', ['response' => $data]);

            throw new TickAfricaUnavailable('Lien de paiement absent.', 201, null, 'NO_PAYMENT_URL', [], 'Champs reçus : '.implode(', ', array_keys($data)).('' !== $url ? ' · payment_url = '.$url : ''));
        }

        // Les places affichées changent dès qu'un paiement aboutit : on relira le stock
        $this->cache->deleteItem($this->cacheKey($seance->eventId));

        return [
            'order_id' => (string) ($data['order_id'] ?? ''),
            'payment_url' => $url,
            'amount' => is_numeric($data['amount'] ?? null) ? (int) round((float) $data['amount']) : null,
        ];
    }

    /** Garde la dernière commande échouée, pour l'afficher dans /admin (sans données personnelles). */
    public function recordFailure(TickAfricaUnavailable $e, string $seance, string $returnUrl = ''): void
    {
        $item = $this->cache->getItem('billetterie.last_failure');
        $this->cache->save($item->set([
            'at' => (new \DateTimeImmutable())->format('c'),
            'seance' => $seance,
            'return_url' => $returnUrl,
            'status' => $e->getCode(),
            'error' => $e->apiError,
            'message' => $e->apiMessage ?: $e->getMessage(),
            'fields' => array_keys($e->fieldErrors),
        ])->expiresAfter(86400 * 14));
    }

    /**
     * @return array{at: string, seance: string, status: int, error: string, message: string, fields: list<string>}|null
     */
    public function lastFailure(): ?array
    {
        $item = $this->cache->getItem('billetterie.last_failure');

        return $item->isHit() ? $item->get() : null;
    }

    /** Ce que signifie une erreur de commande et ce qu'il faut faire, pour /admin. */
    public static function explain(string $error, int $status): string
    {
        return match (true) {
            'RETURN_URL_NOT_REGISTERED' === $error => 'L\'URL de retour envoyée (ci-dessus) n\'est pas enregistrée sur la clé. Dans le back-office Tick Africa, « API & intégrations », ajoutez-la sur la clé exactement à l\'identique (https, nom de domaine, chemin). Ou bien saisissez ici, dans « URL de retour après paiement », une URL déjà enregistrée sur la clé.',
            'MISSING_SCOPE' === $error =>'La clé n\'a pas le droit de créer des commandes : ajoutez-lui la portée orders:write dans le back-office Tick Africa (API & intégrations).',
            'INVALID_API_KEY' === $error, 401 === $status => 'Tick Africa refuse la clé : régénérez-la et saisissez-la à nouveau.',
            'VALIDATION_ERROR' === $error => 'Tick Africa refuse des données de la commande (champs en cause ci-dessous). Si c\'est return_url : enregistrez l\'URL de retour sur la clé.',
            'INVALID_PROMO_CODE' === $error => 'Un acheteur a saisi un code promo inconnu, expiré ou épuisé. Si c\'est un code que vous diffusez, vérifiez-le dans le back-office Tick Africa (onglet « Codes promo » de l\'événement).',
            'IDEMPOTENCY_KEY_REUSED' === $error => 'Même tentative renvoyée avec des données différentes. Le site réessaie désormais tout seul : ce cas ne devrait plus bloquer l\'acheteur.',
            'EVENT_REQUIRES_SEAT_SELECTION' === $error => 'Événement avec plan de salle : non vendable par l\'API. Passez-le en placement libre.',
            'EVENT_NOT_ON_SALE' === $error, 'PRODUCT_UNAVAILABLE' === $error => 'L\'événement ou le billet n\'est pas en vente chez Tick Africa.',
            'NO_PAYMENT_URL' === $error => 'Tick Africa a accepté la commande mais n\'a pas renvoyé de lien de paiement exploitable.',
            'RATE_LIMITED' === $error => 'Trop de commandes en une minute (limite Tick Africa : 60/min).',
            0 === $status => 'Tick Africa n\'a pas répondu à temps (réseau ou panne). Réessayez ; si cela persiste, contactez support@tick.africa.',
            $status >= 500 => 'Panne chez Tick Africa. Réessayez plus tard ou contactez support@tick.africa.',
            default => 'Erreur non répertoriée : transmettez ce message au support Tick Africa.',
        };
    }

    /** Message à montrer à l'acheteur quand Tick Africa refuse ou ne répond pas. */
    public static function message(TickAfricaUnavailable $e): string
    {
        return match ($e->apiError) {
            'INSUFFICIENT_STOCK' => 'Il ne reste plus assez de places pour cette séance. Réduisez le nombre de billets ou choisissez une autre séance.',
            'PRODUCT_UNAVAILABLE', 'EVENT_NOT_ON_SALE', 'EVENT_REQUIRES_SEAT_SELECTION' => 'Cette séance n\'est plus en vente. Choisissez-en une autre.',
            'INVALID_PROMO_CODE' => 'Ce code promo n\'est pas accepté. Corrigez-le, ou effacez-le pour payer au tarif normal : vous n\'avez pas été débité.',
            'VALIDATION_ERROR' => 'Vérifiez vos coordonnées : Tick Africa ne les a pas acceptées.',
            'RATE_LIMITED', 'REQUEST_IN_PROGRESS' => 'Beaucoup de monde réserve en ce moment. Réessayez dans quelques secondes.',
            'MISSING_SCOPE', 'INVALID_API_KEY', 'NO_PAYMENT_URL', 'RETURN_URL_NOT_REGISTERED' => 'La vente en ligne est momentanément indisponible. Réessayez un peu plus tard ou écrivez-nous sur WhatsApp au 0166617878 : vous n\'avez pas été débité.',
            default => 'La billetterie ne répond pas pour le moment. Réessayez dans un instant : vous n\'avez pas été débité.',
        };
    }

    /**
     * Champ du formulaire en cause dans un VALIDATION_ERROR de Tick Africa.
     *
     * @return array<string, string>
     */
    public static function fieldErrors(TickAfricaUnavailable $e): array
    {
        $map = ['customer.first_name' => 'prenom', 'customer.last_name' => 'nom', 'customer.email' => 'email', 'customer.phone' => 'telephone', 'items.0.quantity' => 'quantite', 'promo_code' => 'code_promo'];
        $errors = 'INVALID_PROMO_CODE' === $e->apiError ? ['code_promo' => 'Code inconnu, expiré ou épuisé.'] : [];
        foreach ($e->fieldErrors as $field => $messages) {
            if (isset($map[$field])) {
                $errors[$map[$field]] = \is_array($messages) ? (string) reset($messages) : (string) $messages;
            }
        }

        return $errors;
    }

    private function build(Evenement $evenement, ?Direct $direct): Seance
    {
        $seance = static fn (string $status, string $reason): Seance => new Seance($evenement, $status, direct: $direct, reason: $reason);

        if ($evenement->complet) {
            return $seance(Seance::COMPLET, 'complet_force');
        }
        if ($evenement->debut() <= new \DateTimeImmutable()) {
            return $seance(Seance::PASSEE, 'passee');
        }
        [$status, $reason, $tarifs, $stale, $nom] = $this->vente($evenement->tickafricaEventId, $evenement->tarifs());

        return new Seance($evenement, $status, $tarifs, $direct, $stale, $reason, $nom);
    }

    /**
     * Ce que Tick Africa permet de vendre sur un événement.
     *
     * @param list<string> $productIds billets retenus ; vide : toutes les places
     *
     * @return array{0: string, 1: string, 2: list<Tarif>, 3: bool, 4: string} [état, raison, tarifs, relevé ancien, nom chez Tick Africa]
     */
    private function vente(string $eventId, array $productIds): array
    {
        if ('' === $eventId || !$this->tickAfrica->isConfigured()) {
            return [Seance::INDISPONIBLE, '' === $eventId ? 'non_reliee' : 'sans_cle', [], false, ''];
        }

        [$event, $stale, $notFound] = $this->event($eventId);
        if ($notFound) {
            return [Seance::FERMEE, 'introuvable', [], false, ''];
        }
        if (null === $event) {
            return [Seance::INDISPONIBLE, 'injoignable', [], false, ''];
        }

        $products = array_values(array_filter(\is_array($event['products'] ?? null) ? $event['products'] : [], 'is_array'));
        if ([] !== $productIds) {
            // Billets choisis dans /admin
            $products = array_filter($products, static fn (array $p): bool => \in_array(strtolower((string) ($p['id'] ?? '')), $productIds, true));
        } else {
            // Sinon les places (type « ticket »), en écartant boissons et goodies…
            // sauf si Tick Africa nomme autrement ses places : on garde alors tout
            $places = array_filter($products, static fn (array $p): bool => 'ticket' === ($p['type'] ?? 'ticket'));
            $products = [] !== $places ? $places : $products;
        }
        $tarifs = array_values(array_filter(array_map(Tarif::fromApi(...), $products)));

        [$status, $reason] = match (true) {
            !($event['sellable_via_api'] ?? false) => [Seance::FERMEE, 'plan_de_salle'],
            !($event['is_on_sale'] ?? false) => [Seance::FERMEE, 'pas_en_vente'],
            [] === $tarifs => [Seance::FERMEE, [] !== $productIds ? 'billets_non_trouves' : 'aucun_billet'],
            [] === array_filter($tarifs, static fn (Tarif $t): bool => $t->available) => [Seance::COMPLET, 'epuise'],
            default => [Seance::EN_VENTE, ''],
        };

        return [$status, $reason, $tarifs, $stale, (string) ($event['name'] ?? '')];
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: bool, 2: bool} [événement, relevé ancien, introuvable]
     */
    private function event(string $eventId): array
    {
        $item = $this->cache->getItem($this->cacheKey($eventId));
        if ($item->isHit()) {
            return $item->get();
        }

        $last = $this->cache->getItem($this->cacheKey($eventId).'.last');

        try {
            $value = [$this->tickAfrica->event($eventId), false, false];
            $item->expiresAfter(self::FRESH_TTL);
            $this->cache->save($last->set($value[0])->expiresAfter(self::LAST_GOOD_TTL));
        } catch (TickAfricaUnavailable $e) {
            // Introuvable : l'événement n'est plus publié (ou n'est pas à nous)
            $value = 404 === $e->getCode() ? [null, false, true] : [$last->isHit() ? $last->get() : null, true, false];
            $item->expiresAfter(self::RETRY_TTL); // on ne martèle pas une API en difficulté
        }

        $this->cache->save($item->set($value));

        return $value;
    }

    private function cacheKey(string $eventId): string
    {
        return 'tickafrica.event.'.$eventId;
    }
}
