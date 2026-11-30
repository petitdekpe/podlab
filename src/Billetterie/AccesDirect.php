<?php

namespace App\Billetterie;

use App\Entity\Direct;
use App\Site\DateFr;

/**
 * L'accès en ligne à un direct ou à une séance à la demande, vendu par le même formulaire que les places en
 * salle : les billets sont ceux de son événement Tick Africa (celui dont les
 * codes ouvrent la page /live).
 */
final class AccesDirect
{
    use Vendable;

    public readonly string $key;
    public readonly \DateTimeImmutable $startsAt;
    public readonly string $eventId;

    /**
     * @param list<Tarif> $tarifs
     */
    public function __construct(
        public readonly Direct $direct,
        public readonly string $status,
        public readonly array $tarifs = [],
        /** Pourquoi l'accès n'est pas en vente (voir Seance::REASONS), pour l'administration */
        public readonly string $reason = '',
    ) {
        $this->key = 'direct-'.$direct->getId();
        $this->startsAt = $direct->debutAffiche();
        $this->eventId = $direct->tickafricaEventId;
    }

    public function jour(): string
    {
        return DateFr::jour($this->startsAt);
    }

    public function jourCourt(): string
    {
        return DateFr::jourCourt($this->startsAt);
    }

    public function semaineCourte(): string
    {
        return DateFr::semaineCourte($this->startsAt);
    }

    public function moisCourt(): string
    {
        return DateFr::moisCourt($this->startsAt);
    }

    public function heure(): string
    {
        return DateFr::heure($this->startsAt);
    }

    /**
     * L'accès, au format « item » de Google Analytics.
     *
     * @return array<string, string|int>
     */
    public function article(Tarif $tarif): array
    {
        return [
            'item_id' => $this->key,
            'item_name' => $this->direct->aLaDemande ? 'Séance à la demande · '.$this->direct->titre : 'Direct en ligne · '.$this->jourCourt(),
            'item_variant' => $tarif->name,
            'price' => $tarif->price,
        ];
    }
}
