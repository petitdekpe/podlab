<?php

namespace App\Billetterie;

use App\Entity\Direct;
use App\Entity\Evenement;
use App\Live\TickAfrica;
use App\Live\TickAfricaUnavailable;
use App\Programme\Programme;
use App\Repository\LiveCodeRepository;
use App\Site\DateFr;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Rapport complet de chaque évènement du compte Tick Africa, pour /admin/rapport.
 *
 * Évènements : ceux de GET /events, ceux cités par une commande, et ceux reliés
 * dans /admin (évènements et directs). Un évènement qui quitte la liste de Tick
 * Africa reste donc dans le rapport.
 *
 * Deux niveaux de lecture :
 * - la liste des commandes (GET /orders) donne tickets, recette, remises, canal
 *   et dates ;
 * - le détail de chaque commande (GET /orders/{id}), seul à porter les tarifs,
 *   les codes promo et le contrôle des billets à l'entrée. Un appel par commande :
 *   chaque détail est donc gardé en cache, et un rapport incomplet se complète à
 *   l'affichage suivant.
 *
 * Aucune donnée d'acheteur ni code de billet n'est gardé ou affiché : les
 * acheteurs sont seulement comptés.
 */
final class Rapport
{
    private const CACHE_KEY = 'rapport.compte.v1.';
    private const CACHE_DETAIL = 'rapport.commande.v1.';
    private const TTL = 60;
    private const TTL_DETAIL = 7776000; // 90 jours

    private const CANAUX = ['api' => 'Site (API)', 'web' => 'Tick Africa (web)'];
    private const DELAIS = ['Plus de 30 jours avant', 'De 8 à 30 jours avant', 'De 2 à 7 jours avant', 'La veille', 'Le jour même, avant le début', 'Après le début'];
    private const MOMENTS = ['Nuit (0h à 6h)', 'Matin (6h à 12h)', 'Après-midi (12h à 18h)', 'Soir (18h à minuit)'];
    private const PANIERS = ['1 billet', '2 billets', '3 ou 4 billets', '5 billets et plus'];

    public function __construct(
        private readonly TickAfrica $tickAfrica,
        private readonly Ventes $ventes,
        private readonly Programme $programme,
        private readonly LiveCodeRepository $codes,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function complet(bool $actualiser = false): array
    {
        $releves = array_map(static fn (Evenement $e): Evenement => $e->releve(), $this->programme->tousEvenements());
        $item = $this->cache->getItem(self::CACHE_KEY.md5($this->tickAfrica->maskedKey().serialize($releves)));
        if (!$actualiser && $item->isHit()) {
            return $item->get();
        }

        $rapport = $this->calculer(new \DateTimeImmutable(), $actualiser);
        // Incomplet ou en erreur : le prochain affichage reprend la lecture
        if ($rapport['complet']) {
            $this->cache->save($item->set($rapport)->expiresAfter(self::TTL));
        }

        return $rapport;
    }

    /**
     * @return array<string, mixed>
     */
    private function calculer(\DateTimeImmutable $now, bool $actualiser): array
    {
        $configure = $this->tickAfrica->isConfigured();
        $test = $this->tickAfrica->isTestMode();
        $erreurs = [];

        // 1. Évènements publiés, et commandes de tout le compte
        $listes = [];
        $listeOk = false;
        $commandes = [];
        $commandesOk = $configure;
        if (!$configure) {
            $erreurs[] = 'Aucune clé API Tick Africa : renseignez-la dans /admin › Paramètres.';
        } else {
            try {
                foreach ($this->tickAfrica->events() as $e) {
                    if ('' !== $id = self::id($e['id'] ?? '')) {
                        $listes[$id] = $e;
                    }
                }
                $listeOk = true;
            } catch (TickAfricaUnavailable $e) {
                $erreurs[] = 403 === $e->getCode()
                    ? 'La clé Tick Africa n\'a pas la portée events:read : la liste des évènements est indisponible.'
                    : 'Tick Africa n\'a pas renvoyé la liste des évènements : seuls ceux cités par une commande ou reliés dans /admin figurent ici.';
            }
            try {
                $commandes = $this->ventes->commandes();
            } catch (TickAfricaUnavailable $e) {
                $commandesOk = false;
                $erreurs[] = 403 === $e->getCode()
                    ? 'La clé Tick Africa n\'a pas la portée orders:read : les ventes sont indisponibles.'
                    : 'Tick Africa n\'a pas renvoyé la liste des commandes : les ventes sont indisponibles.';
                $this->logger->warning('Rapport : commandes illisibles ({message}).', ['message' => $e->getMessage()]);
            }
        }

        $parEvent = [];
        foreach ($commandes as $cle => $c) {
            $parEvent[self::id($c['event']['id'] ?? $c['event_id'] ?? '')][(string) $cle] = $c;
        }

        // 2. Liens avec /admin : séances (capacité) et directs
        $seances = [];
        foreach ($this->programme->tousEvenements() as $e) {
            $seances[self::id($e->tickafricaEventId)][] = $e;
        }
        $directs = [];
        try {
            foreach ($this->programme->tousDirects() as $d) {
                $directs[self::id($d->tickafricaEventId)][] = $this->direct($d, $now);
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'Base de données illisible : les directs ne figurent pas dans le rapport.';
            $this->logger->warning('Rapport : directs illisibles ({message}).', ['message' => $e->getMessage()]);
        }

        // 3. Fiche de chaque évènement
        $ids = array_values(array_filter(array_map('strval', array_keys($listes + $parEvent + $seances + $directs)), static fn (string $id): bool => '' !== $id));
        $fiches = [];
        foreach ($ids as $id) {
            $fiches[$id] = $this->fiche($id, $listes[$id] ?? null, $listeOk, $parEvent[$id] ?? [], $configure, $now);
        }

        // 4. Détail des commandes validées
        [$details, $attendus, $refus, $nouvelles, $pause] = $this->details($fiches, $parEvent, $test, $now, $actualiser);

        // 5. Chiffres
        $evenements = [];
        $toutes = [];
        $acheteurs = [];
        foreach ($fiches as $id => $fiche) {
            $lignes = [];
            foreach ($parEvent[$id] ?? [] as $cle => $c) {
                $ligne = self::ligne($c, $details[$cle] ?? null);
                $lignes[] = $ligne;
                if ($ligne['payee'] && ($test || !$ligne['test']) && '' !== $ligne['acheteur']) {
                    $acheteurs[$ligne['acheteur']][$id] = true;
                }
            }
            $chiffres = self::chiffres($fiche, $lignes, $commandesOk, $test);
            $toutes = array_merge($toutes, $chiffres['retenues']);
            unset($chiffres['retenues']);

            $evenements[$id] = $fiche + [
                'seances' => array_map(static fn (Evenement $e): array => ['libelle' => $e->libelle(), 'capacite' => $e->places()], $seances[$id] ?? []),
                'directs' => $directs[$id] ?? [],
            ] + $chiffres;
            $capacites = array_column($evenements[$id]['seances'], 'capacite');
            $capacite = [] === $capacites || \in_array(null, $capacites, true) ? null : (int) array_sum($capacites);
            $evenements[$id]['capacite'] = $capacite;
            $evenements[$id]['taux_remplissage'] = $capacite > 0 && null !== $chiffres['billets'] ? $chiffres['billets'] / $capacite : null;
        }

        // Du plus récent au plus ancien ; sans date à la fin
        uasort($evenements, static fn (array $a, array $b): int => ($b['debut'] ?? '') <=> ($a['debut'] ?? ''));

        $devises = array_values(array_unique(array_column($toutes, 'devise')));
        $detaillees = array_sum(array_column($evenements, 'detaillees'));

        return [
            'at' => $now->format('c'),
            'configure' => $configure,
            'test' => $test,
            'erreurs' => $erreurs,
            'commandes_ok' => $commandesOk,
            'hors_base' => $this->programme->horsBase(),
            'detail' => [
                'lues' => $detaillees,
                'attendues' => $attendus,
                'refus' => $refus,
                // La page se recharge seule tant que la lecture avance
                'reprendre' => $detaillees < $attendus && null === $refus && ($nouvelles > 0 || $pause),
                'pause' => $pause,
            ],
            'complet' => [] === $erreurs && $detaillees === $attendus,
            'evenements' => $evenements,
            'global' => [
                'evenements' => \count($evenements),
                'a_venir' => \count(array_filter($evenements, static fn (array $e): bool => \in_array($e['phase'], ['avant', 'en_cours'], true))),
                'passes' => \count(array_filter($evenements, static fn (array $e): bool => 'termine' === $e['phase'])),
                'devise' => 1 === \count($devises) ? $devises[0] : ([] === $devises ? 'XOF' : null),
                'acheteurs' => $commandesOk ? \count($acheteurs) : null,
                'fideles' => $commandesOk ? \count(array_filter($acheteurs, static fn (array $ids): bool => \count($ids) > 1)) : null,
                'entrees' => $detaillees === $attendus && $commandesOk ? (int) array_sum(array_column(array_column($evenements, 'entrees'), 'scannes')) : null,
            ] + self::totaux($toutes, $commandesOk, \count($devises) > 1)
              + [
                  'canaux' => self::repartition($toutes, 'canal'),
                  'jours' => self::jours($toutes),
              ],
        ];
    }

    /**
     * @param array<string, mixed>|null           $liste     évènement tel que listé par Tick Africa
     * @param array<array<string, mixed>> $commandes commandes de l'évènement
     *
     * @return array<string, mixed>
     */
    private function fiche(string $id, ?array $liste, bool $listeOk, array $commandes, bool $configure, \DateTimeImmutable $now): array
    {
        $detail = [];
        $erreur = null;
        if ($configure) {
            try {
                $detail = $this->tickAfrica->event($id);
            } catch (TickAfricaUnavailable $e) {
                $erreur = 404 === $e->getCode()
                    ? 'Tick Africa ne trouve plus cet évènement : stock et fiche indisponibles.'
                    : 'Tick Africa n\'a pas renvoyé la fiche de cet évènement : stock indisponible.';
            }
        }
        $e = $detail + ($liste ?? []);
        $commande = [] !== $commandes ? reset($commandes) : [];

        $debut = self::moment($e['starts_at'] ?? null);
        $fin = self::moment($e['ends_at'] ?? null) ?? $debut?->modify('+3 hours');

        $produits = [];
        foreach (\is_array($e['products'] ?? null) ? $e['products'] : [] as $p) {
            if (\is_array($p) && '' !== $pid = self::id($p['id'] ?? '')) {
                $produits[$pid] = [
                    'nom' => (string) ($p['name'] ?? $pid),
                    'type' => (string) ($p['type'] ?? 'ticket'),
                    'prix' => is_numeric($p['price'] ?? null) ? (float) $p['price'] : null,
                    'restants' => is_numeric($p['available_quantity'] ?? null) ? max(0, (int) $p['available_quantity']) : null,
                    'disponible' => isset($p['is_available']) ? (bool) $p['is_available'] : null,
                ];
            }
        }

        return [
            'id' => $id,
            'nom' => (string) ($e['name'] ?? $commande['event']['name'] ?? 'Évènement sans nom'),
            'lieu' => (string) ($e['location'] ?? ''),
            'devise' => (string) ($e['currency'] ?? $commande['currency'] ?? 'XOF'),
            'lien' => str_starts_with((string) ($e['public_url'] ?? ''), 'https://') ? $e['public_url'] : null,
            'debut' => $debut?->format('c'),
            'fin' => $fin?->format('c'),
            'phase' => match (true) {
                null === $debut => null,
                $now >= $fin => 'termine',
                $now >= $debut => 'en_cours',
                default => 'avant',
            },
            'en_vente' => isset($e['is_on_sale']) ? (bool) $e['is_on_sale'] : null,
            // Sans la liste de Tick Africa, on ne peut pas dire qu'un évènement en est absent
            'hors_liste' => $listeOk && null === $liste,
            'erreur' => $erreur,
            'dates' => array_values(array_filter(array_map(static fn ($d): ?array => \is_array($d) ? ['nom' => (string) ($d['name'] ?? ''), 'debut' => self::moment($d['starts_at'] ?? null)?->format('c')] : null, \is_array($e['dates'] ?? null) ? $e['dates'] : []))),
            'produits' => $produits,
        ];
    }

    /** @return array<string, mixed> */
    private function direct(Direct $d, \DateTimeImmutable $now): array
    {
        try {
            $codes = $this->codes->stats($now->modify('-90 seconds'), $d);
        } catch (\Throwable) {
            $codes = null;
        }

        return [
            'titre' => $d->titre,
            'ouverture' => $d->ouverture()->format('c'),
            'fin' => $d->fin()->format('c'),
            'phase' => $d->phase($now),
            'codes' => $codes,
        ];
    }

    /**
     * Détail des commandes validées : du cache quand il est à jour, sinon de Tick
     * Africa (les jamais lues d'abord).
     *
     * @param array<string, array<string, mixed>>                 $fiches
     * @param array<string, array<string, array<string, mixed>>> $parEvent
     *
     * @return array{array<string, array<string, mixed>>, int, int|null, int, bool} détails, nombre attendu, refus HTTP, nombre jamais lu jusqu'ici et obtenu maintenant, pause pour le quota
     */
    private function details(array $fiches, array $parEvent, bool $test, \DateTimeImmutable $now, bool $actualiser): array
    {
        $details = [];
        $items = [];
        $manquantes = [];
        $perimees = [];
        $attendues = 0;
        foreach ($fiches as $id => $fiche) {
            foreach ($parEvent[$id] ?? [] as $cle => $c) {
                if (!self::payee($c) || (!$test && !empty($c['is_test'])) || '' === (string) ($c['id'] ?? '')) {
                    continue;
                }
                ++$attendues;
                // Une commande modifiée (statut, billets, montant) est relue
                $item = $this->cache->getItem(self::CACHE_DETAIL.sha1($cle.'|'.($c['status'] ?? '').'|'.($c['tickets_count'] ?? '').'|'.($c['amount'] ?? '')));
                $items[$cle] = $item;
                if (!$item->isHit()) {
                    $manquantes[] = (string) $cle;
                    continue;
                }
                $details[$cle] = $item->get();
                if (!self::aJour($details[$cle]['lu'], $fiche, $now, $actualiser)) {
                    $perimees[] = (string) $cle;
                }
            }
        }

        $aLire = array_merge($manquantes, $perimees);
        if ([] === $aLire) {
            return [$details, $attendues, null, 0, false];
        }

        $reponse = $this->tickAfrica->orderDetails($aLire);
        foreach ($reponse['commandes'] as $cle => $commande) {
            $details[$cle] = self::resume($commande, $now);
            $this->cache->saveDeferred($items[$cle]->set($details[$cle])->expiresAfter(self::TTL_DETAIL));
        }
        $this->cache->commit();

        return [$details, $attendues, $reponse['refus'], \count(array_intersect_key($reponse['commandes'], array_flip($manquantes))), $reponse['pause']];
    }

    /**
     * Seuls les contrôles à l'entrée changent après l'achat. Autour de l'évènement
     * (3 h avant à 24 h après), un détail est relu au bout de 5 minutes ; avant,
     * au bout d'un jour ; après, une dernière lecture suffit.
     *
     * @param array<string, mixed> $fiche
     */
    private static function aJour(int $lu, array $fiche, \DateTimeImmutable $now, bool $actualiser): bool
    {
        $age = $now->getTimestamp() - $lu;
        if (null === $fiche['debut']) {
            return !$actualiser && $age < 3600;
        }
        $ouvre = strtotime($fiche['debut']) - 10800;
        $ferme = strtotime($fiche['fin']) + 86400;

        return match (true) {
            $now->getTimestamp() < $ouvre => $age < 86400,
            $now->getTimestamp() <= $ferme => !$actualiser && $age < 300,
            default => $lu > $ferme,
        };
    }

    /**
     * Ce que le rapport garde d'une commande : ni acheteur, ni code de billet.
     *
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private static function resume(array $c, \DateTimeImmutable $now): array
    {
        $items = [];
        foreach (\is_array($c['items'] ?? null) ? $c['items'] : [] as $i) {
            if (\is_array($i)) {
                $items[] = [
                    'produit' => self::id($i['product_id'] ?? ''),
                    'nom' => (string) ($i['product_name'] ?? ''),
                    'quantite' => (int) ($i['quantity'] ?? 0),
                    'montant' => (float) ($i['amount'] ?? 0),
                ];
            }
        }
        $billets = [];
        foreach (\is_array($c['tickets'] ?? null) ? $c['tickets'] : [] as $t) {
            if (\is_array($t)) {
                $billets[] = [
                    'utilise' => !empty($t['is_used']),
                    'a' => \is_string($t['used_at'] ?? null) ? $t['used_at'] : null,
                ];
            }
        }
        $promo = $c['promo_code'] ?? null;
        $promo = \is_array($promo) ? ($promo['code'] ?? '') : $promo;
        $paiement = \is_array($c['payment'] ?? null) ? $c['payment'] : [];

        return [
            'lu' => $now->getTimestamp(),
            'items' => $items,
            'billets' => $billets,
            'promo' => strtoupper(trim((string) $promo)),
            'moyen' => (string) ($paiement['method'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $c */
    private static function payee(array $c): bool
    {
        return \in_array(strtolower((string) ($c['status'] ?? '')), Ventes::PAYEES, true);
    }

    /**
     * @param array<string, mixed>      $c      commande de la liste
     * @param array<string, mixed>|null $detail
     *
     * @return array<string, mixed>
     */
    private static function ligne(array $c, ?array $detail): array
    {
        $source = strtolower((string) ($c['source'] ?? ''));
        $client = \is_array($c['customer'] ?? null) ? $c['customer'] : [];
        $acheteur = strtolower(trim((string) (($client['email'] ?? '') ?: ($client['phone'] ?? ''))));

        return [
            'reference' => (string) ($c['reference'] ?? $c['id'] ?? ''),
            'statut' => strtolower((string) ($c['status'] ?? '')),
            'payee' => self::payee($c),
            'test' => !empty($c['is_test']),
            'canal' => self::CANAUX[$source] ?? ('' === $source ? 'Non précisé' : $source),
            'billets' => (int) ($c['tickets_count'] ?? 0),
            'montant' => (float) ($c['amount'] ?? 0),
            'remise' => (float) ($c['discount_amount'] ?? 0),
            'devise' => (string) ($c['currency'] ?? 'XOF'),
            'date' => self::moment($c['created_at'] ?? null)?->format('c'),
            'acheteur' => '' === $acheteur ? '' : hash('sha256', $acheteur),
            'detail' => $detail,
        ];
    }

    /**
     * @param array<string, mixed>       $fiche
     * @param list<array<string, mixed>> $lignes toutes les commandes de l'évènement
     *
     * @return array<string, mixed> avec « retenues » : les commandes comptées dans les ventes
     */
    private static function chiffres(array $fiche, array $lignes, bool $commandesOk, bool $test): array
    {
        usort($lignes, static fn (array $a, array $b): int => ($b['date'] ?? '') <=> ($a['date'] ?? ''));
        $reelles = array_values(array_filter($lignes, static fn (array $l): bool => $test || !$l['test']));
        $retenues = array_values(array_filter($reelles, static fn (array $l): bool => $l['payee']));
        $totaux = self::totaux($retenues, $commandesOk, false);

        // Stock : seuls les produits « ticket » sont des places ; inconnu si l'un d'eux l'est
        $places = array_filter($fiche['produits'], static fn (array $p): bool => 'ticket' === $p['type']);
        $stocks = array_column($places, 'restants');
        $restants = [] === $stocks || \in_array(null, $stocks, true) ? null : (int) array_sum($stocks);
        $offerts = null !== $restants && null !== $totaux['billets'] ? $totaux['billets'] + $restants : null;

        // Tarifs, codes promo, paiements et entrées : d'après les commandes détaillées
        $detaillees = array_values(array_filter($retenues, static fn (array $l): bool => null !== $l['detail']));
        $tarifs = [];
        foreach ($fiche['produits'] as $id => $p) {
            $tarifs[$id] = $p + ['vendus' => 0, 'montant' => 0.0];
        }
        $promos = [];
        $moyens = [];
        $emis = 0;
        $scans = [];
        $scannes = 0;
        foreach ($detaillees as $l) {
            foreach ($l['detail']['items'] as $i) {
                $id = $i['produit'] ?: $i['nom'];
                $tarifs[$id] ??= ['nom' => $i['nom'] ?: $id, 'type' => 'ticket', 'prix' => null, 'restants' => null, 'disponible' => null, 'vendus' => 0, 'montant' => 0.0];
                $tarifs[$id]['vendus'] += $i['quantite'];
                $tarifs[$id]['montant'] += $i['montant'];
            }
            if ('' !== $code = $l['detail']['promo']) {
                $promos[$code] ??= ['commandes' => 0, 'billets' => 0, 'remise' => 0.0, 'recette' => 0.0];
                ++$promos[$code]['commandes'];
                $promos[$code]['billets'] += $l['billets'];
                $promos[$code]['remise'] += $l['remise'];
                $promos[$code]['recette'] += $l['montant'];
            }
            if ('' !== $moyen = $l['detail']['moyen']) {
                $moyens[$moyen] = ($moyens[$moyen] ?? 0) + 1;
            }
            foreach ($l['detail']['billets'] as $b) {
                ++$emis;
                if ($b['utilise']) {
                    ++$scannes;
                    if (null !== $moment = self::moment($b['a'])) {
                        $scans[] = $moment;
                    }
                }
            }
        }

        sort($scans);
        $arrivees = [];
        foreach ($scans as $s) {
            // Tranches de 15 minutes
            $tranche = $s->setTime((int) $s->format('H'), intdiv((int) $s->format('i'), 15) * 15);
            $cle = $tranche->format('c');
            $arrivees[$cle] = ($arrivees[$cle] ?? 0) + 1;
        }

        // Quand les commandes sont passées, et leur taille
        $delais = $moments = $paniers = [];
        $debut = null === $fiche['debut'] ? null : new \DateTimeImmutable($fiche['debut']);
        foreach ($retenues as $l) {
            $paniers[] = $l + ['tranche' => self::PANIERS[match (true) { $l['billets'] <= 1 => 0, 2 === $l['billets'] => 1, $l['billets'] <= 4 => 2, default => 3 }]];
            if (null === $date = self::moment($l['date'])) {
                continue;
            }
            $moments[] = $l + ['tranche' => self::MOMENTS[intdiv((int) $date->format('G'), 6)]];
            if (null !== $debut) {
                $jours = (int) $date->setTime(0, 0)->diff($debut->setTime(0, 0))->format('%r%a');
                $delais[] = $l + ['tranche' => self::DELAIS[match (true) { $date >= $debut => 5, $jours <= 0 => 4, 1 === $jours => 3, $jours <= 7 => 2, $jours <= 30 => 1, default => 0 }]];
            }
        }

        $parAcheteur = array_count_values(array_filter(array_column($retenues, 'acheteur')));
        $statuts = self::repartition($reelles, 'statut');
        $dates = array_filter(array_column($retenues, 'date'));
        $hier = (new \DateTimeImmutable('-24 hours'))->getTimestamp();

        return $totaux + [
            'retenues' => $retenues,
            'restants' => $restants,
            'offerts' => $offerts,
            'taux_ventes' => $offerts > 0 ? $totaux['billets'] / $offerts : null,
            'acheteurs' => $commandesOk ? \count($parAcheteur) : null,
            'acheteurs_reguliers' => $commandesOk ? \count(array_filter($parAcheteur, static fn (int $n): bool => $n > 1)) : null,
            'h24' => $commandesOk ? (int) array_sum(array_column(array_filter($retenues, static fn (array $l): bool => null !== $l['date'] && strtotime($l['date']) >= $hier), 'billets')) : null,
            'premiere_vente' => [] === $dates ? null : min($dates),
            'derniere_vente' => [] === $dates ? null : max($dates),
            'detaillees' => \count($detaillees),
            'tarifs' => array_values($tarifs),
            'promos' => $promos,
            'moyens' => $moyens,
            'entrees' => [
                'emis' => $emis,
                'scannes' => $scannes,
                'taux' => $emis > 0 ? $scannes / $emis : null,
                'premiere' => [] === $scans ? null : $scans[0]->format('c'),
                'derniere' => [] === $scans ? null : $scans[\count($scans) - 1]->format('c'),
                'arrivees' => $arrivees,
            ],
            'canaux' => self::repartition($retenues, 'canal'),
            'jours' => self::jours($retenues),
            'delais' => self::ordonner(self::repartition($delais, 'tranche'), self::DELAIS),
            'moments' => self::ordonner(self::repartition($moments, 'tranche'), self::MOMENTS),
            'paniers' => self::ordonner(self::repartition($paniers, 'tranche'), self::PANIERS),
            'statuts' => $statuts,
            'tests_exclues' => \count($lignes) - \count($reelles),
            'commandes_liste' => $lignes,
        ];
    }

    /**
     * Totaux de commandes validées. Tout est null si les commandes sont illisibles ;
     * les montants aussi si les devises sont mélangées.
     *
     * @param list<array<string, mixed>> $lignes
     *
     * @return array<string, int|float|null>
     */
    private static function totaux(array $lignes, bool $commandesOk, bool $devisesMelees): array
    {
        $payantes = array_filter($lignes, static fn (array $l): bool => $l['montant'] > 0);
        $gratuites = array_filter($lignes, static fn (array $l): bool => $l['montant'] <= 0);
        $recette = (float) array_sum(array_column($lignes, 'montant'));
        $remises = (float) array_sum(array_column($lignes, 'remise'));
        $billetsPayants = (int) array_sum(array_column($payantes, 'billets'));

        $totaux = [
            'commandes' => \count($lignes),
            'billets' => (int) array_sum(array_column($lignes, 'billets')),
            'gratuites' => \count($gratuites),
            'billets_gratuits' => (int) array_sum(array_column($gratuites, 'billets')),
            'recette' => $recette,
            'remises' => $remises,
            'brut' => $recette + $remises,
            'panier' => [] !== $payantes ? $recette / \count($payantes) : null,
            'prix_moyen' => $billetsPayants > 0 ? $recette / $billetsPayants : null,
        ];
        if ($devisesMelees) {
            $totaux = array_replace($totaux, ['recette' => null, 'remises' => null, 'brut' => null, 'panier' => null, 'prix_moyen' => null]);
        }

        return $commandesOk ? $totaux : array_fill_keys(array_keys($totaux), null);
    }

    /**
     * @param list<array<string, mixed>> $lignes
     *
     * @return array<string, array{commandes: int, billets: int, recette: float}>
     */
    private static function repartition(array $lignes, string $champ): array
    {
        $groupes = [];
        foreach ($lignes as $l) {
            $g = &$groupes[(string) $l[$champ]];
            $g ??= ['commandes' => 0, 'billets' => 0, 'recette' => 0.0];
            ++$g['commandes'];
            $g['billets'] += $l['billets'];
            $g['recette'] += $l['montant'];
            unset($g);
        }
        uasort($groupes, static fn (array $a, array $b): int => $b['billets'] <=> $a['billets']);

        return $groupes;
    }

    /**
     * @param array<string, mixed> $groupes
     * @param list<string>         $ordre
     *
     * @return array<string, mixed>
     */
    private static function ordonner(array $groupes, array $ordre): array
    {
        return array_replace(array_intersect_key(array_flip($ordre), $groupes), $groupes);
    }

    /**
     * Ventes jour par jour (heure du Bénin), avec le cumul.
     *
     * @param list<array<string, mixed>> $lignes
     *
     * @return list<array{jour: string, commandes: int, billets: int, recette: float, cumul: int}>
     */
    private static function jours(array $lignes): array
    {
        $datees = [];
        foreach ($lignes as $l) {
            if (null !== $date = self::moment($l['date'])) {
                $datees[] = ['jour' => $date->format('Y-m-d')] + $l;
            }
        }
        $groupes = self::repartition($datees, 'jour');
        ksort($groupes);

        $jours = [];
        $cumul = 0;
        foreach ($groupes as $jour => $g) {
            $jours[] = ['jour' => $jour] + $g + ['cumul' => $cumul += $g['billets']];
        }

        return $jours;
    }

    /** Date de Tick Africa, ramenée à l'heure du Bénin (supposée telle sans fuseau). */
    private static function moment(mixed $valeur): ?\DateTimeImmutable
    {
        if (!\is_string($valeur) || '' === $valeur) {
            return null;
        }
        try {
            return DateFr::local(new \DateTimeImmutable($valeur, DateFr::zone()));
        } catch (\Exception) {
            return null;
        }
    }

    private static function id(mixed $id): string
    {
        return strtolower(trim((string) $id));
    }
}
