<?php

declare(strict_types=1);

namespace App\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Yaml\Yaml;

/**
 * Garde-fou de l'ADR 0011 §4 : les e-mails de commande sont mis en file dans la transaction de la transition
 * parce que le transport « async » est Doctrine sur la connexion de l'ORM. Un passage à Redis / AMQP (ou une
 * surcharge du DSN) enverrait un e-mail pour une transaction annulée : ce test doit alors
 * échouer, et l'envoi après commit être revu. Le `.env` n'étant plus embarqué dans l'image de production, le DSN
 * est fixé en dur, en Doctrine, dans les fichiers compose de production (jamais interpolé depuis l'hôte).
 */
final class TransportEmailsTransactionnelTest extends TestCase
{
    private const RACINE = __DIR__.'/../../..';

    public function testLeDsnParDefautEstDoctrineSurLaConnexionDeLOrm(): void
    {
        $variables = (new Dotenv())->parse((string) file_get_contents(self::RACINE.'/.env'), '.env');

        self::assertArrayHasKey('MESSENGER_TRANSPORT_DSN', $variables);
        self::assertMatchesRegularExpression('#^doctrine://default(\?|$)#', $variables['MESSENGER_TRANSPORT_DSN'], 'Transport Doctrine sur la connexion « default » (celle de l\'ORM).');
    }

    public function testAucunAutreFichierDEnvironnementNeSurchargeLeDsn(): void
    {
        foreach (glob(self::RACINE.'/.env.*') ?: [] as $fichier) {
            if (str_ends_with($fichier, '.local') || str_ends_with($fichier, '.dist')) {
                continue; // fichiers propres au poste, non versionnés
            }
            $variables = (new Dotenv())->parse((string) file_get_contents($fichier), basename($fichier));
            self::assertArrayNotHasKey('MESSENGER_TRANSPORT_DSN', $variables, basename($fichier).' ne doit pas surcharger le transport des e-mails.');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fournisseurFichiersComposeProduction(): iterable
    {
        yield 'compose.prod.yaml' => ['compose.prod.yaml'];
        yield 'compose.dokploy.yaml' => ['compose.dokploy.yaml'];
    }

    #[DataProvider('fournisseurFichiersComposeProduction')]
    public function testLesFichiersComposeDeProductionGardentLeTransportDoctrine(string $fichier): void
    {
        $compose = Yaml::parseFile(self::RACINE.'/'.$fichier, Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($compose['services'] ?? null, $fichier.' doit déclarer des services.');

        $definitions = [];
        foreach ($compose['services'] as $nomService => $service) {
            $environnement = $service['environment'] ?? [];
            if (!\is_array($environnement)) {
                continue;
            }
            foreach ($environnement as $cle => $valeur) {
                if (\is_int($cle) && \is_string($valeur) && str_starts_with($valeur, 'MESSENGER_TRANSPORT_DSN=')) {
                    $definitions[$nomService][] = substr($valeur, \strlen('MESSENGER_TRANSPORT_DSN='));
                } elseif ('MESSENGER_TRANSPORT_DSN' === $cle) {
                    $definitions[$nomService][] = (string) $valeur;
                }
            }
        }

        foreach (['php', 'worker'] as $obligatoire) {
            self::assertArrayHasKey($obligatoire, $definitions, sprintf('Le service « %s » de %s doit définir MESSENGER_TRANSPORT_DSN (plus de .env dans l\'image).', $obligatoire, $fichier));
        }
        foreach ($definitions as $nomService => $valeurs) {
            foreach ($valeurs as $valeur) {
                self::assertStringNotContainsString('${', $valeur, sprintf('%s, service « %s » : le DSN doit être fixé en dur, sans interpolation ${...}.', $fichier, $nomService));
                self::assertMatchesRegularExpression('#^doctrine://default(\?|$)#', $valeur, sprintf('%s, service « %s » : le transport des e-mails doit rester Doctrine sur la connexion « default ».', $fichier, $nomService));
            }
        }
    }

    public function testLesEmailsSontRoutesVersLeTransportAsyncAlimenteParLeDsn(): void
    {
        $messenger = Yaml::parseFile(self::RACINE.'/config/packages/messenger.yaml')['framework']['messenger'];

        self::assertSame('async', $messenger['routing'][SendEmailMessage::class] ?? null, 'SendEmailMessage doit passer par le transport « async ».');
        $async = $messenger['transports']['async'];
        $dsn = \is_array($async) ? ($async['dsn'] ?? null) : $async;
        self::assertSame('%env(MESSENGER_TRANSPORT_DSN)%', $dsn);
    }

    public function testSeulLEnvironnementDeTestRemplaceLeTransport(): void
    {
        $config = Yaml::parseFile(self::RACINE.'/config/packages/messenger.yaml');

        foreach ($config as $section => $contenu) {
            if (!str_starts_with((string) $section, 'when@') || 'when@test' === $section) {
                continue;
            }
            self::assertArrayNotHasKey('transports', $contenu['framework']['messenger'] ?? [], $section.' ne doit pas redéfinir les transports.');
        }
        self::assertSame('in-memory://', $config['when@test']['framework']['messenger']['transports']['async'] ?? null);
    }

    public function testLaConnexionDefaultEstCelleDeLOrm(): void
    {
        $doctrine = Yaml::parseFile(self::RACINE.'/config/packages/doctrine.yaml')['doctrine'];

        self::assertArrayNotHasKey('connections', $doctrine['dbal'], 'Une seule connexion DBAL (« default ») : celle de l\'ORM et du transport.');
        self::assertArrayNotHasKey('entity_managers', $doctrine['orm'], 'Un seul EntityManager, sur la connexion « default ».');
    }
}
