<?php

declare(strict_types=1);

namespace App\Tests\Functional\Suivi;

use App\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Suivi Matomo : une seule fois sur chaque page (front, erreurs, back-office) quand MATOMO_SITE_ID est défini,
 * absent sinon. Pages d'erreur : client non debug (voir PagesErreurTest, vider var/cache/test après modification).
 */
final class SuiviMatomoTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private const string VARIABLE = 'MATOMO_SITE_ID';

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
        parent::tearDown();
    }

    private static function activer(): void
    {
        $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = '5';
    }

    private static function assertSuivi(KernelBrowser $client, string $url): void
    {
        $html = (string) $client->getResponse()->getContent();
        $head = explode('</head>', $html)[0];
        self::assertSame(1, substr_count($head, '//matomo.cf2m.tech/'), "Suivi présent une fois dans le <head> : $url");
        self::assertStringContainsString("_paq.push(['setSiteId', '5'])", $head, $url);
    }

    /** @return iterable<string, array{string, int}> */
    public static function pagesPubliques(): iterable
    {
        yield 'accueil' => ['/fr', 200];
        yield 'catalogue' => ['/ro/catalogue', 200];
        yield 'connexion' => ['/fr/connexion', 200];
        yield '404' => ['/fr/nexiste-pas', 404];
    }

    #[DataProvider('pagesPubliques')]
    public function testLeFrontEtLa404SontSuivis(string $url, int $statut): void
    {
        self::activer();
        $client = static::createClient(['debug' => false]);
        $client->request('GET', $url);

        self::assertResponseStatusCodeSame($statut);
        self::assertSuivi($client, $url);
    }

    public function testLaPageErreur500EstSuivie(): void
    {
        self::activer();
        $client = static::createClient(['debug' => false]);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            KernelEvents::CONTROLLER,
            static function (ControllerEvent $event): void {
                if ($event->isMainRequest()) {
                    throw new \RuntimeException('Panne simulée.');
                }
            },
        );
        $client->request('GET', '/fr');

        self::assertResponseStatusCodeSame(500);
        self::assertSuivi($client, '/fr (500)');
    }

    public function testLeBackOfficeEstSuivi(): void
    {
        self::activer();
        $client = static::createClient();
        $client->loginUser(UserFactory::new()->admin()->create());

        foreach (['/admin', '/admin/product', '/admin/product/new', '/admin/order'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSuivi($client, $url);
        }
    }

    public function testAucunSuiviSansIdentifiant(): void
    {
        $client = static::createClient();
        $client->loginUser(UserFactory::new()->admin()->create());

        foreach (['/fr', '/admin'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsStringIgnoringCase('matomo', (string) $client->getResponse()->getContent(), $url);
        }
    }
}
