<?php

declare(strict_types=1);

namespace App\Tests\Functional\Credits;

use App\Enum\AppLocale;
use App\Enum\PhotoCreditRemark;
use App\Service\Credits\PhotoCredit;
use App\Service\Credits\PhotoCreditCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Page « Crédits photos » (étape 21) : publique, traduite (fr, en, nl, ro), liée depuis le pied de page,
 * une entrée par photo créditée (27 produits + 2 photos de l'accueil), avec lien Commons, auteur, licence
 * (lien vers son texte, sauf domaine public) et remarque traduite. Données : config/photo_credits.yaml.
 * La base est réinitialisée (donc vide) : la page affiche le nom du produit en base qui utilise la photo, et ne
 * reprend celui du fichier que s'il n'y en a pas ; le résultat ne doit pas dépendre des tests précédents.
 */
final class PageCreditsPhotosTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    private const int NOMBRE_DE_PHOTOS = 29;

    /** @return iterable<string, array{string}> */
    public static function langues(): iterable
    {
        foreach (AppLocale::values() as $langue) {
            yield $langue => [$langue];
        }
    }

    /** @param array<string, string> $parametres */
    private function traduire(string $cle, string $langue, array $parametres = []): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans($cle, $parametres, 'messages', $langue);
    }

    /** @return list<PhotoCredit> */
    private function credits(): array
    {
        return self::getContainer()->get(PhotoCreditCatalog::class)->all();
    }

    #[DataProvider('langues')]
    public function testLaPageEstTraduiteEtListeChaquePhoto(string $langue): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/'.$langue.'/credits-photos');

        self::assertResponseIsSuccessful();
        self::assertSame($langue, $crawler->filter('html')->attr('lang'));
        self::assertSame($this->traduire('photo_credits.title', $langue), trim($crawler->filter('main h1')->text()), 'Titre traduit.');
        self::assertStringContainsString($this->traduire('photo_credits.intro', $langue), $crawler->filter('main')->text(), 'Introduction traduite.');
        self::assertStringContainsString($this->traduire('photo_credits.fictional', $langue), $crawler->filter('main')->text(), 'Mention « boutique fictive, marques » traduite.');

        $entrees = $crawler->filter('main .credit-entry');
        self::assertCount(self::NOMBRE_DE_PHOTOS, $entrees, 'Une entrée par photo (27 produits + 2 photos de l\'accueil).');
        self::assertCount(\count($this->credits()), $entrees, 'Une entrée par crédit de la source unique.');
    }

    #[DataProvider('langues')]
    public function testChaqueEntreeCiteSourceAuteurEtLicence(string $langue): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/'.$langue.'/credits-photos');
        $entrees = $crawler->filter('main .credit-entry');

        foreach ($this->credits() as $index => $credit) {
            $entree = $entrees->eq($index);
            $titre = trim($entree->filter('h3')->text());
            self::assertSame($credit->productName ?? $this->traduire('photo_credits.home_page', $langue), $titre, "Nom du produit ou « page d'accueil » ({$credit->file}).");

            $source = $entree->filter('a.credit-source');
            self::assertSame($credit->sourceUrl, $source->attr('href'), "Lien vers la page Commons ({$credit->file}).");
            self::assertStringStartsWith('https://commons.wikimedia.org/wiki/File:', (string) $source->attr('href'));
            self::assertSame($credit->sourceTitle, trim($source->text()), "Titre du fichier source tel quel ({$credit->file}).");

            $texte = $entree->text();
            self::assertStringContainsString($credit->author ?? $this->traduire('photo_credits.author_unknown', $langue), $texte, "Auteur ({$credit->file}).");

            $lienLicence = $entree->filter('a[rel="license"]');
            if (null === $credit->license->url()) {
                self::assertCount(0, $lienLicence);
                self::assertStringContainsString($this->traduire('photo_credits.public_domain', $langue), $texte, "Domaine public indiqué ({$credit->file}).");
            } else {
                self::assertSame($credit->license->url(), $lienLicence->attr('href'), "Lien vers le texte de la licence ({$credit->file}).");
                self::assertSame($credit->license->value, trim($lienLicence->text()), "Libellé de licence tel quel ({$credit->file}).");
            }

            if (null !== $credit->remark) {
                $attendue = $this->traduire('photo_credits.remark.'.$credit->remark->value, $langue, ['instrument' => $credit->instrument ?? '']);
                self::assertStringContainsString($attendue, $texte, "Remarque traduite ({$credit->file}).");
            }

            $this->assertMiniature($entree, $credit);
        }
    }

    #[DataProvider('langues')]
    public function testLePiedDePageLieLaPageDesCreditsDansLaLangueCourante(string $langue): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/'.$langue.'/catalogue');

        $lien = $crawler->filter('footer a[href="/'.$langue.'/credits-photos"]');
        self::assertCount(1, $lien, 'Lien « Crédits photos » dans le pied de page.');
        self::assertSame($this->traduire('layout.footer.photo_credits', $langue), trim($lien->text()));

        $client->click($lien->link());
        self::assertResponseIsSuccessful();
        self::assertRouteSame('app_photo_credits', ['_locale' => $langue]);
    }

    public function testChaqueRemarqueEstTraduiteDansChaqueLangue(): void
    {
        self::bootKernel();
        $traducteur = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $traducteur);

        foreach (AppLocale::values() as $langue) {
            foreach (PhotoCreditRemark::cases() as $remarque) {
                self::assertTrue(
                    $traducteur->getCatalogue($langue)->defines('photo_credits.remark.'.$remarque->value, 'messages'),
                    "Clé photo_credits.remark.{$remarque->value} définie en « $langue ».",
                );
            }
        }
    }

    private function assertMiniature(Crawler $entree, PhotoCredit $credit): void
    {
        $src = (string) $entree->filter('img')->attr('src');
        if ($credit->isHomePage()) {
            self::assertMatchesRegularExpression('#^/assets/images/decouvrir/[a-z0-9-]+-[A-Za-z0-9_-]{7}\.jpg$#', $src, "Miniature de l'accueil servie par AssetMapper ({$credit->file}).");
        } else {
            self::assertMatchesRegularExpression('#/media/cache/(resolve/)?product_thumb/'.preg_quote($credit->file, '#').'$#', $src, "Miniature LiipImagine du produit ({$credit->file}).");
        }
        self::assertSame('', $entree->filter('img')->attr('alt'), 'Miniature décorative : le nom est écrit à côté.');
    }
}
