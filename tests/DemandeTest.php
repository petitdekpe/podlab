<?php

namespace App\Tests;

use App\Entity\Direct;
use App\Entity\LiveCode;
use App\Live\SuperCode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Séance à la demande : 24 h à partir du lancement, pause seule, ni retour ni avance.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class DemandeTest extends WebTestCase
{
    private const EVENT = '44444444-4444-4444-8444-444444444444';
    private const TARIF = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const VIDEO = 'abcdefghijk';

    private KernelBrowser $client;
    private string $superCode;
    private EntityManagerInterface $em;
    /** Nombre de billets présentés à Tick Africa */
    private int $validations = 0;
    /** Dernier jeton CSRF vu sur un lecteur */
    private string $jeton = '';
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        [$this->superCode, $hash] = SuperCode::generate();
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'TICKAFRICA_API_KEY' => 'ta_test_cle', 'LIVE_SUPERCODE_HASH' => $hash] as $nom => $valeur) {
            $this->env[$nom] = $_SERVER[$nom] ?? false;
            $_SERVER[$nom] = $_ENV[$nom] = $valeur;
        }

        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        static::getContainer()->get('cache.app')->clear();

        static::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $corps = json_decode((string) ($options['body'] ?? ''), true);
            if (str_contains($url, '/tickets/validate')) {
                ++$this->validations;
            }

            return new MockResponse(json_encode(['success' => true, 'data' => match (true) {
                str_contains($url, '/tickets/validate') => ['valid' => true, 'reason' => 'ok', 'ticket' => ['code' => $corps['code']]],
                str_ends_with($url, '/events/'.self::EVENT) => ['id' => self::EVENT, 'name' => 'Replay', 'is_on_sale' => true, 'sellable_via_api' => true, 'products' => [
                    ['id' => self::TARIF, 'name' => 'Séance', 'type' => 'ticket', 'price' => '3000', 'available_quantity' => 500, 'is_available' => true],
                ]],
                default => [],
            }]));
        }));
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('cache.app')->clear();
        foreach ($this->env as $nom => $valeur) {
            unset($_SERVER[$nom], $_ENV[$nom]);
            if (false !== $valeur) {
                $_SERVER[$nom] = $_ENV[$nom] = $valeur;
            }
        }
        parent::tearDown();
    }

    public function testThePositionNeverGoesBackNorJumpsAhead(): void
    {
        $code = new LiveCode(self::nouvelleOffre(), 'A1xxxx');
        $t = new \DateTimeImmutable('2030-01-01 12:00:00');

        $code->avancer(500, $t);
        self::assertSame(0, $code->getPosition(), 'pas lancée');

        $code->lancerSeance($t);
        $code->lancerSeance($t->modify('+1 hour'));
        self::assertEquals($t, $code->getSeanceLanceeAt(), 'un second clic ne repousse pas les 24 h');

        $code->avancer(15, $t->modify('+15 seconds'));
        self::assertSame(15, $code->getPosition());
        $code->avancer(3, $t->modify('+30 seconds'));
        self::assertSame(15, $code->getPosition(), 'pas de retour');
        $code->avancer(3600, $t->modify('+45 seconds'));
        self::assertSame(35, $code->getPosition(), 'pas d\'avance : au plus le temps écoulé, plus la marge');

        // Une heure de pause, annoncée par les relevés réguliers : elle ne donne pas d'avance
        $code->avancer(35, $t->modify('+1 hour'));
        $code->avancer(3000, $t->modify('+1 hour 15 seconds'));
        self::assertSame(55, $code->getPosition());

        self::assertFalse($code->isSeanceExpiree($t->modify('+24 hours -1 second')));
        self::assertTrue($code->isSeanceExpiree($t->modify('+24 hours')));
    }

    public function testEnteringTheCodeDoesNotStartTheTwentyFourHours(): void
    {
        $offre = $this->offre();
        $this->saisirCode($offre, 'A1xxxx');

        self::assertSelectorTextContains('.live__panel-title', 'prête');
        self::assertSelectorNotExists('[data-controller="vod-player"]');
        self::assertNull($this->billet()->getSeanceLanceeAt());
        // Sans lancement, la vidéo n'est pas donnée
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertStringNotContainsString(self::VIDEO, (string) $this->client->getResponse()->getContent());

        $this->client->submitForm("Lancer ma séance (24 h)");
        $this->client->followRedirect();
        self::assertSelectorExists('[data-controller="vod-player"]');
        self::assertStringNotContainsString(self::VIDEO, (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('.live__watermark', 'Billet A1xxxx');

        $donnees = $this->appel($offre, 'flux');
        self::assertSame([self::VIDEO, 0], [$donnees['videoId'], $donnees['position']]);
        self::assertEqualsWithDelta(Direct::DUREE_SEANCE, ($donnees['expire'] - $donnees['maintenant']) / 1000, 5);
    }

    public function testPlaybackResumesWhereItStoppedOnAnotherDevice(): void
    {
        $offre = $this->offre();
        $this->lancer($offre, 'A1xxxx');

        // Premier appareil : 4 secondes vues
        $this->appel($offre, 'suivi', ['position' => '4']);
        self::assertSame(4, $this->billet()->getPosition());

        // Autre appareil, même code : il reprend au même endroit, sans nouvel appel à Tick Africa
        $this->client->getCookieJar()->clear();
        $this->saisirCode($offre, 'A1xxxx');
        self::assertSelectorExists('[data-controller="vod-player"]');
        self::assertSelectorTextContains('[data-vod-player-target="join"]', 'Reprendre la séance');
        self::assertSame(4, $this->appel($offre, 'flux')['position']);
        self::assertSame(1, $this->validations);

        // La main est retirée : le jeton du billet change
        $this->billet()->setClaimToken('un-autre-appareil');
        $this->em->flush();
        $this->appel($offre, 'suivi', ['position' => '6'], 409);
        self::assertSame(4, $this->billet()->getPosition(), 'l\'ancien appareil n\'écrit plus rien');
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertSelectorTextContains('.live__panel-title', 'autre appareil');
    }

    public function testTheSessionExpiresAfterTwentyFourHours(): void
    {
        $offre = $this->offre();
        $this->lancer($offre, 'A1xxxx');
        $csrf = $this->csrf();
        $this->vieillir('-24 hours -1 minute');

        foreach (['flux', 'suivi'] as $action) {
            $this->client->request('POST', '/a-la-demande/'.$offre->getId().'/'.$action, server: ['HTTP_X_CSRF_TOKEN' => $csrf]);
            self::assertResponseStatusCodeSame(410);
        }
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertSelectorTextContains('.live__panel-title', 'a expiré');

        // Ressaisir le code ne redonne rien
        $this->client->getCookieJar()->clear();
        $this->saisirCode($offre, 'A1xxxx');
        self::assertSelectorTextContains('.live__panel-title', 'a expiré');
    }

    public function testAVideoWatchedToTheEndCannotBeReplayed(): void
    {
        $offre = $this->offre();
        $this->lancer($offre, 'A1xxxx');
        $csrf = $this->csrf();

        $this->appel($offre, 'suivi', ['position' => '5', 'fin' => '1']);
        self::assertNotNull($this->billet()->getSeanceTermineeAt());

        $this->client->request('POST', '/a-la-demande/'.$offre->getId().'/flux', server: ['HTTP_X_CSRF_TOKEN' => $csrf]);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertSelectorTextContains('.live__panel-title', 'terminée');
    }

    public function testASessionStartedBeforeTheOfferClosesKeepsItsTwentyFourHours(): void
    {
        $offre = $this->offre();
        $this->lancer($offre, 'A1xxxx');

        $this->fermerOffre($offre);
        $this->client->getCookieJar()->clear();
        // Depuis la page générale, sur un nouvel appareil
        $this->client->request('GET', '/a-la-demande');
        self::assertResponseRedirects('/a-la-demande/'.$offre->getId());
        $this->saisirCode($offre, 'A1xxxx');
        self::assertSelectorExists('[data-controller="vod-player"]');
        self::assertSame(self::VIDEO, $this->appel($offre, 'flux')['videoId']);
    }

    public function testAfterTheOfferClosesNothingNewStarts(): void
    {
        $offre = $this->offre();
        $this->saisirCode($offre, 'A1xxxx');
        $this->fermerOffre($offre);

        $crawler = $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertSelectorTextContains('.live__panel-title', 'plus disponible');

        // Un billet jamais saisi n'est pas consommé chez Tick Africa
        $this->client->getCookieJar()->clear();
        $this->saisirCode($offre, 'B2xxxx');
        self::assertSelectorTextContains('.live__error', 'période pour lancer');
        self::assertSame(1, $this->validations);

        // 24 h après la clôture, plus aucune séance ne peut courir : le code n'est plus demandé
        $this->fermerOffre($offre, '-25 hours');
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        self::assertSelectorTextContains('.live__panel-title', 'plus disponible');
        self::assertSelectorNotExists('input[name="code"]');
    }

    public function testItIsSoldOnTheHomePageAndStaysOffTheLivePage(): void
    {
        $offre = $this->offre();

        $this->client->request('GET', '/live');
        self::assertSelectorTextContains('.live__panel-title', 'Aucun direct');

        $crawler = $this->client->request('GET', '/');
        self::assertSelectorNotExists('.live-banner');
        self::assertCount(1, $crawler->filter('input[data-demande][value="direct-'.$offre->getId().'|'.self::TARIF.'"]:not([disabled])'));
        self::assertSelectorTextContains('.dial--direct .dial__venue', 'À la demande');
        self::assertSelectorTextContains('dialog .modal__title', 'Regardez quand vous voulez');
        self::assertSelectorExists('.order__rules a[href="/a-la-demande"]');
        self::assertSelectorNotExists('.order__rules a[href="/live"]');
    }

    public function testTheAdminAddsItAlongsideALiveWithItsOwnTickAfricaEvent(): void
    {
        $now = new \DateTimeImmutable();
        $direct = new Direct($now->modify('-1 hour'), $now->modify('+2 days'));
        $direct->tickafricaEventId = '55555555-5555-4555-8555-555555555555';
        $this->em->persist($direct);
        $this->em->flush();

        $this->client->request('GET', '/admin/connexion');
        $this->client->submit($this->client->getCrawler()->filter('form')->form(['supercode' => $this->superCode]));

        $this->client->request('GET', '/admin/directs/nouveau?demande=1');
        self::assertSelectorExists('input[name="aLaDemande"][checked]');
        $this->client->submitForm('Enregistrer', ['event' => $direct->tickafricaEventId]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.adm-alert--error', 'son propre événement');

        // Il chevauche le direct : c'est permis
        $this->client->submitForm('Enregistrer', ['event' => self::EVENT, 'youtube' => self::VIDEO]);
        self::assertResponseRedirects('/admin/directs');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.adm-alert--ok', 'Séance à la demande ajoutée');

        // Des billets validés : le type ne change plus
        $offre = $this->em->getRepository(Direct::class)->findOneBy(['aLaDemande' => true]);
        $this->em->persist(new LiveCode($offre, 'A1xxxx'));
        $this->em->flush();
        $this->client->request('GET', '/admin/codes');
        self::assertSelectorTextContains('.adm-table', 'pas encore lancée');
        $this->client->request('GET', '/admin/directs/'.$offre->getId());
        $form = $this->client->getCrawler()->selectButton('Enregistrer')->form();
        $form['aLaDemande']->untick();
        $this->client->submit($form);
        self::assertStringContainsString('ne peut plus changer', implode(' ', $this->client->getCrawler()->filter('.adm-alert--error')->each(fn ($n) => $n->text())));
    }

    private static function nouvelleOffre(): Direct
    {
        $now = new \DateTimeImmutable();
        $offre = new Direct($now->modify('-1 day'), $now->modify('+7 days'));
        $offre->aLaDemande = true;
        $offre->tickafricaEventId = self::EVENT;
        $offre->youtube = self::VIDEO;

        return $offre;
    }

    private function offre(): Direct
    {
        $offre = self::nouvelleOffre();
        $this->em->persist($offre);
        $this->em->flush();

        return $offre;
    }

    private function fermerOffre(Direct $offre, string $depuis = '-1 minute'): void
    {
        $now = new \DateTimeImmutable();
        $this->em->find(Direct::class, $offre->getId())->setFenetre($now->modify('-3 days'), $now->modify($depuis));
        $this->em->flush();
    }

    private function saisirCode(Direct $offre, string $code): void
    {
        $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        $this->client->submitForm('Accéder à ma séance', ['code' => $code]);
        $this->client->followRedirect();
    }

    private function lancer(Direct $offre, string $code): void
    {
        $this->saisirCode($offre, $code);
        $this->client->submitForm("Lancer ma séance (24 h)");
        $this->client->followRedirect();
    }

    private function csrf(): string
    {
        return (string) $this->client->getCrawler()->filter('[data-controller="vod-player"]')->attr('data-vod-player-csrf-value');
    }

    /**
     * Appel du lecteur, avec le jeton de la page actuelle.
     *
     * @param array<string, string> $champs
     *
     * @return array<string, mixed>
     */
    private function appel(Direct $offre, string $action, array $champs = [], int $statut = 200): array
    {
        $page = $this->client->request('GET', '/a-la-demande/'.$offre->getId());
        $lecteur = $page->filter('[data-controller="vod-player"]');
        // La page « autre appareil » n'a plus de lecteur : on garde le dernier jeton vu
        if ($lecteur->count()) {
            $this->jeton = (string) $lecteur->attr('data-vod-player-csrf-value');
        }
        $this->client->request('POST', '/a-la-demande/'.$offre->getId().'/'.$action, $champs, server: ['HTTP_X_CSRF_TOKEN' => $this->jeton]);
        self::assertResponseStatusCodeSame($statut);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** Recule le lancement, comme si le temps avait passé. */
    private function vieillir(string $decalage): void
    {
        $this->em->createQuery('UPDATE '.LiveCode::class.' c SET c.seanceLanceeAt = :at')
            ->setParameter('at', new \DateTimeImmutable($decalage), 'datetime_immutable')->execute();
        $this->em->clear();
    }

    private function billet(): LiveCode
    {
        $this->em->clear();

        return $this->em->getRepository(LiveCode::class)->findOneBy([]);
    }
}
