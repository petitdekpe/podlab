<?php

namespace App\Billetterie;

/**
 * Ce que le formulaire de réservation sait vendre : une séance en salle ou
 * l'accès à un direct. La classe fournit $status et $tarifs.
 */
trait Vendable
{
    public function onSale(): bool
    {
        return Seance::EN_VENTE === $this->status;
    }

    public function soldOut(): bool
    {
        return Seance::COMPLET === $this->status;
    }

    public function tarif(string $id): ?Tarif
    {
        foreach ($this->tarifs as $tarif) {
            if ($tarif->id === $id) {
                return $tarif;
            }
        }

        return null;
    }

    /** @return list<Tarif> */
    public function tarifsEnVente(): array
    {
        return array_values(array_filter($this->tarifs, static fn (Tarif $t): bool => $t->available));
    }
}
