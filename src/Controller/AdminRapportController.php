<?php

namespace App\Controller;

use App\Billetterie\Rapport;
use App\Site\DateFr;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rapport complet des évènements du compte Tick Africa (accès verrouillé par
 * AdminAccessListener, comme tout /admin).
 */
#[Route('/admin/rapport')]
final class AdminRapportController extends AbstractController
{
    use AdminPageTrait;

    public function __construct(private readonly Rapport $rapport)
    {
    }

    #[Route('', name: 'app_admin_rapport', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->laisserLeTemps();

        return $this->page($this->render('admin/rapport.html.twig', [
            'active' => 'rapport',
            'r' => $this->rapport->complet($request->query->getBoolean('actualiser')),
        ]));
    }

    /** Une ligne par commande, sans donnée d'acheteur. */
    #[Route('/commandes.csv', name: 'app_admin_rapport_export', methods: ['GET'])]
    public function export(): Response
    {
        $this->laisserLeTemps();
        $rapport = $this->rapport->complet();
        if (!$rapport['commandes_ok']) {
            $this->addFlash('admin_error', 'Export impossible : les commandes sont illisibles pour le moment.');

            return $this->redirectToRoute('app_admin_rapport');
        }

        $lignes = [['evenement', 'debut', 'reference', 'date_commande', 'statut', 'test', 'canal', 'billets', 'tarifs', 'montant', 'remise', 'devise', 'code_promo', 'billets_controles']];
        $date = static fn (?string $d): string => null === $d ? '' : DateFr::local(new \DateTimeImmutable($d))->format('d/m/Y H:i');
        foreach ($rapport['evenements'] as $e) {
            foreach ($e['commandes_liste'] as $c) {
                $detail = $c['detail'];
                $lignes[] = [
                    $e['nom'], $date($e['debut']), $c['reference'], $date($c['date']), $c['statut'], $c['test'] ? 'oui' : 'non', $c['canal'], $c['billets'],
                    // Détail pas encore lu : cases vides, jamais des zéros
                    null === $detail ? '' : implode(' + ', array_map(static fn (array $i): string => $i['quantite'].' × '.$i['nom'], $detail['items'])),
                    number_format($c['montant'], 2, ',', ''), number_format($c['remise'], 2, ',', ''), $c['devise'],
                    $detail['promo'] ?? '',
                    null === $detail ? '' : \count(array_filter($detail['billets'], static fn (array $b): bool => $b['utilise'])),
                ];
            }
        }

        $csv = implode("\r\n", array_map(static fn (array $l): string => implode(';', array_map(self::cellule(...), $l)), $lignes));
        $response = new Response("\xEF\xBB\xBF".$csv."\r\n"); // BOM : Excel lit bien l'UTF-8
        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="rapport-commandes.csv"');

        return $this->page($response);
    }

    /** De nombreux appels à Tick Africa : plus que les 30 secondes habituelles de PHP. */
    private function laisserLeTemps(): void
    {
        if (\function_exists('set_time_limit')) {
            set_time_limit(90);
        }
    }

    /** Neutralise les formules (=, +, -, @) pour les tableurs. */
    private static function cellule(string|int $valeur): string
    {
        $valeur = str_replace([';', "\r", "\n"], [',', ' ', ' '], (string) $valeur);

        return '' !== $valeur && str_contains('=+-@', $valeur[0]) ? "'".$valeur : $valeur;
    }
}
