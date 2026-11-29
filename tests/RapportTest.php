<?php

namespace App\Tests;

use App\Live\SuperCode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Rapport des évènements du compte (/admin/rapport).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RapportTest extends WebTestCase
{
    private const LISTE = '11111111-1111-4111-8111-111111111111';
    /** Absent de GET /events : seule une commande le cite */
    private const DISPARU = '22222222-2222-4222-8222-222222222222';
    private const TARIF = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private string $code;
    /** @var array<string, string|false> */
    private array $env = [];
    /** @var list<string> */
    private array $urls = [];
    /** Détails encore refusés pour excès de demandes */
    private bool $quota = false;
    /** Valeur de l'en-tête x-ratelimit-remaining */
    private int $restant = 119;
    private int $commandesEnPlus = 0;

    protected function setUp(): void
    {
        [$this->code, $hash] = SuperCode::generate();
        // D'autres tests effacent les séances d'origine : on les redéfinit
        foreach ([
            'DATABASE_URL' => 'sqlite:///:memory:', 'TICKAFRICA_API_KEY' => 'ta_live_cle', 'LIVE_SUPERCODE_HASH' => $hash,
            'TICKAFRICA_SEANCE_MARINA_22' => '', 'TICKAFRICA_SEANCE_MARINA_28' => '', 'TICKAFRICA_SEANCE_WOLOGUEDE_28' => '',
        ] as $nom => $valeur) {
            $this->env[$nom] = $_SERVER[$nom] ?? false;
            $_SERVER[$nom] = $_ENV[$nom] = $valeur;
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->env as $nom => $valeur) {
            if (false === $valeur) {
                unset($_SERVER[$nom], $_ENV[$nom]);
            } else {
                $_SERVER[$nom] = $_ENV[$nom] = $valeur;
            }
        }
    }

    public function testLockedWithoutSupercode(): void
    {
        $client = $this->client();
        foreach (['/admin/rapport', '/admin/rapport/commandes.csv'] as $url) {
            $client->request('GET', $url);
            self::assertResponseRedirects('/admin/connexion');
        }
        self::assertSame([], $this->urls);
    }

    public function testEveryEventOfTheAccountIsReported(): void
    {
        $client = $this->connecte($this->client());
        $crawler = $client->request('GET', '/admin/rapport');
        self::assertResponseIsSuccessful();

        self::assertCount(2, $crawler->filter('.rp-evenement'));
        $liste = self::texte($crawler->filter('#ev-'.self::LISTE)->text());
        // 2 + 1 billets payés ; la commande en attente et celle de test sont hors des chiffres
        self::assertStringContainsString('Billets vendus 3 2 commandes validées', $liste);
        self::assertStringContainsString('Recette encaissée 18 000 F avant remise : 20 000 F', $liste);
        self::assertStringContainsString('sur 10 billets (vendus + 7 restants)', $liste);
        self::assertStringContainsString('PROMO10', $liste);
        self::assertStringContainsString('2 billets contrôlés sur 3 émis', $liste);
        self::assertStringContainsString('1 de test, hors des chiffres', $liste);

        $disparu = self::texte($crawler->filter('#ev-'.self::DISPARU)->text());
        self::assertStringContainsString('Ancien spectacle', $disparu);
        self::assertStringContainsString('Tick Africa ne trouve plus cet évènement', $disparu);
        self::assertStringContainsString('Billets vendus 1', $disparu);

        // Ni acheteur ni code de billet, à l'écran comme à l'export
        $html = (string) $client->getResponse()->getContent();
        $client->request('GET', '/admin/rapport/commandes.csv');
        self::assertResponseIsSuccessful();
        $csv = (string) $client->getResponse()->getContent();
        foreach ([$html, $csv] as $sortie) {
            self::assertStringNotContainsString('awa@example.test', $sortie);
            self::assertStringNotContainsString('CODE-SECRET', $sortie);
        }
        self::assertStringContainsString('REF-a;', $csv);
        self::assertStringContainsString('2 × Place', $csv);
    }

    public function testQuotaGivesAPartialReportCompletedLater(): void
    {
        $client = $this->connecte($this->client());
        $this->quota = true;
        $crawler = $client->request('GET', '/admin/rapport');

        self::assertSelectorTextContains('.rp-incomplet', '0 commandes détaillées sur 3');
        self::assertSelectorTextContains('.rp-incomplet', 'patientez une minute');
        // La liste des commandes suffit aux ventes ; rien n'est inventé pour le reste
        $liste = self::texte($crawler->filter('#ev-'.self::LISTE)->text());
        self::assertStringContainsString('Billets vendus 3', $liste);
        self::assertStringContainsString('En attente du détail des commandes', $liste);
        self::assertStringContainsString('Billets contrôlés à l\'entrée —', self::texte($crawler->filter('.adm-main')->text()));

        // Refus pour excès de demandes : pas de rechargement automatique en boucle
        self::assertSelectorNotExists('meta[http-equiv="refresh"]');

        $this->quota = false;
        $client->request('GET', '/admin/rapport');
        self::assertSelectorNotExists('.rp-incomplet');

        // Un évènement passé, relu après sa fin, n'est plus redemandé ; sans date connue, si
        $this->urls = [];
        $client->request('GET', '/admin/rapport?actualiser=1');
        self::assertSame(['/orders/e'], array_values(array_filter($this->urls, static fn (string $u): bool => str_starts_with($u, '/orders/'))));
    }

    public function testReadingPausesToLeaveQuotaToTheTicketShop(): void
    {
        $client = $this->connecte($this->client());
        $this->restant = 60;
        $client->request('GET', '/admin/rapport');

        // Le premier lot (les 3 commandes) est lu : plus rien à reprendre
        self::assertSelectorNotExists('.rp-incomplet');

        static::getContainer()->get('cache.app')->clear();
        $this->commandesEnPlus = 10;
        $crawler = $client->request('GET', '/admin/rapport');
        self::assertSelectorTextContains('.rp-incomplet', '6 commandes détaillées sur 13');
        self::assertStringStartsWith('30;', $crawler->filter('meta[http-equiv="refresh"]')->attr('content'));
    }

    private function connecte(KernelBrowser $client): KernelBrowser
    {
        $client->request('GET', '/admin/connexion');
        $client->submit($client->getCrawler()->filter('form')->form(['supercode' => $this->code]));

        return $client;
    }

    private static function texte(string $texte): string
    {
        return trim(preg_replace('/\s+/u', ' ', $texte));
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->getConfiguration()->setUseSchemaEditorApi(true);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        static::getContainer()->get('cache.app')->clear();

        $commande = static fn (string $id, string $event, int $billets, int $montant, int $remise = 0, string $statut = 'validated', bool $test = false): array => [
            'id' => $id, 'reference' => 'REF-'.$id, 'status' => $statut, 'source' => 'api', 'currency' => 'XOF',
            'amount' => $montant.'.00', 'discount_amount' => $remise.'.00', 'tickets_count' => $billets, 'is_test' => $test,
            'created_at' => '2020-03-01T10:00:00+00:00',
            'event' => ['id' => $event, 'name' => self::DISPARU === $event ? 'Ancien spectacle' : 'Grand spectacle'],
            'customer' => ['email' => 'awa@example.test', 'phone' => '+22901000000'],
        ];
        $commandes = [
            $commande('a', self::LISTE, 2, 12000, 2000),
            $commande('b', self::LISTE, 1, 6000),
            $commande('c', self::LISTE, 4, 24000, 0, 'pending'),
            $commande('d', self::LISTE, 5, 30000, 0, 'validated', true),
            $commande('e', self::DISPARU, 1, 0),
        ];
        $evenement = [
            'id' => self::LISTE, 'name' => 'Grand spectacle', 'location' => 'Cotonou', 'currency' => 'XOF',
            'starts_at' => '2020-03-10 20:00:00', 'ends_at' => '2020-03-10 22:00:00', 'is_on_sale' => false,
        ];

        static::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url) use ($commande, $commandes, $evenement): MockResponse {
            for ($n = 0; $n < $this->commandesEnPlus; ++$n) {
                $commandes[] = $commande('x'.$n, self::LISTE, 1, 6000);
            }
            $path = substr((string) parse_url($url, \PHP_URL_PATH), \strlen('/api/partner/v1'));
            $this->urls[] = $path;
            $json = static fn (array $data, array $extra = [], array $headers = []): MockResponse => new MockResponse(json_encode(['success' => true, 'data' => $data] + $extra), ['response_headers' => $headers]);

            if (str_starts_with($path, '/orders/')) {
                if ($this->quota) {
                    return new MockResponse('{}', ['http_code' => 429]);
                }
                $c = array_column($commandes, null, 'id')[basename($path)];

                return $json(extra: [], headers: ['x-ratelimit-remaining' => (string) $this->restant], data: $c + [
                    'promo_code' => 'a' === $c['id'] ? 'promo10' : null,
                    'items' => [['product_id' => self::TARIF, 'product_name' => 'Place', 'quantity' => $c['tickets_count'], 'amount' => $c['amount']]],
                    'tickets' => array_map(static fn (int $n): array => [
                        'code' => 'CODE-SECRET-'.$c['id'].$n, 'is_used' => !('b' === $c['id']), 'used_at' => 'b' === $c['id'] ? null : '2020-03-10T18:50:00+00:00',
                    ], range(1, $c['tickets_count'])),
                ]);
            }

            return match ($path) {
                '/events' => $json([$evenement]),
                '/events/'.self::LISTE => $json($evenement + ['products' => [['id' => self::TARIF, 'name' => 'Place', 'type' => 'ticket', 'price' => '6000.00', 'available_quantity' => 7, 'is_available' => true]]]),
                '/orders' => $json($commandes, ['pagination' => ['current_page' => 1, 'last_page' => 1]]),
                default => new MockResponse('{}', ['http_code' => 404]),
            };
        }));

        return $client;
    }
}
