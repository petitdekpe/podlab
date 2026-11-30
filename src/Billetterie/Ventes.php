<?php

namespace App\Billetterie;

use App\Live\TickAfrica;
use App\Live\TickAfricaUnavailable;

/**
 * Lecture des commandes Tick Africa (GET /orders, portée orders:read),
 * pour le rapport des évènements (/admin/rapport).
 */
final class Ventes
{
    private const PER_PAGE = 100;
    private const MAX_PAGES = 50;

    public const PAYEES = ['validated', 'paid', 'completed', 'complete', 'confirmed', 'success', 'succeeded', 'approved'];

    public function __construct(private readonly TickAfrica $tickAfrica)
    {
    }

    /**
     * Toutes les commandes d'un événement (ou du compte, sans identifiant), page après page.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws TickAfricaUnavailable
     */
    public function commandes(string $eventId = ''): array
    {
        $commandes = [];
        $query = ('' === $eventId ? [] : ['event_id' => $eventId]) + ['per_page' => self::PER_PAGE, 'page' => 1];

        for ($i = 0; $i < self::MAX_PAGES; ++$i) {
            try {
                $reponse = $this->tickAfrica->orders($query);
            } catch (TickAfricaUnavailable $e) {
                // Filtre event_id refusé : liste complète, triée ensuite par billet et événement
                if (!isset($query['event_id']) || \in_array($e->getCode(), [401, 403, 429], true)) {
                    throw $e;
                }
                unset($query['event_id']);
                $reponse = $this->tickAfrica->orders($query);
            }
            $lot = \is_array($reponse['data'] ?? null) ? array_values(array_filter($reponse['data'], 'is_array')) : [];
            $nouvelles = 0;
            foreach ($lot as $n => $commande) {
                $id = (string) ($commande['id'] ?? $commande['order_id'] ?? $commande['reference'] ?? $query['page'].'-'.$n);
                if (!isset($commandes[$id])) {
                    $commandes[$id] = $commande;
                    ++$nouvelles;
                }
            }

            $meta = $reponse['meta'] ?? $reponse['pagination'] ?? null;
            $meta = \is_array($meta) ? $meta : [];
            $meta = \is_array($meta['pagination'] ?? null) ? $meta['pagination'] + $meta : $meta;
            $curseur = $meta['next_cursor'] ?? null;
            $suite = match (true) {
                0 === $nouvelles => false,
                isset($meta['last_page'], $meta['current_page']) => (int) $meta['current_page'] < (int) $meta['last_page'],
                isset($meta['total_pages'], $meta['current_page']) => (int) $meta['current_page'] < (int) $meta['total_pages'],
                \is_string($curseur) && '' !== $curseur => true,
                \array_key_exists('has_more', $meta) => (bool) $meta['has_more'],
                \is_array($reponse['links'] ?? null) && \array_key_exists('next', $reponse['links']) => null !== $reponse['links']['next'],
                default => \count($lot) >= self::PER_PAGE,
            };
            if (!$suite) {
                break;
            }
            if (\is_string($curseur) && '' !== $curseur) {
                $query['cursor'] = $curseur;
            } else {
                ++$query['page'];
            }
        }

        return $commandes;
    }
}
