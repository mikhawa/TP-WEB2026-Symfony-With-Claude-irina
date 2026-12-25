# TP-WEB2026-Symfony-With-Claude

Création d'un site d'e-commerce  sur les instruments de musique.
[Aller au journal](documentation-dev/)

## Récapitulatif Docker



### Accès locaux :

- Site Symfony : http://localhost:8000
- phpMyAdmin : http://localhost:8081
- Mailpit : http://localhost:8025

### Comptes de démo

Créés par les fixtures (`src/Story/AppStory.php`). Mot de passe commun : **`password`**.

| E-mail | Rôle | Nom |
|---|---|---|
| `admin@example.com` | `ROLE_ADMIN` (accès à `/admin`) | Camille Administrateur |
| `client@example.com` | `ROLE_USER` | Julien Martin |
| `lea.dubois@example.com` | `ROLE_USER` | Léa Dubois |
| `marc.lefevre@example.com` | `ROLE_USER` | Marc Lefèvre |
| `sofia.janssens@example.com` | `ROLE_USER` | Sofia Janssens |
| `ioana.popescu@example.com` | `ROLE_USER` | Ioana Popescu |
| `nouveau@example.com` | `ROLE_USER`, adresse e-mail **non vérifiée** (commande impossible tant que le lien n'est pas ouvert : le demander par « Renvoyer l'e-mail de vérification » dans « Mon compte », puis l'ouvrir dans Mailpit) | Nina Nouvelle |

Connexion : http://localhost:8000/fr/connexion — back-office : http://localhost:8000/admin.

Recharger les fixtures (**vide la base de dev**) :

```bash
docker compose exec php php bin/console doctrine:fixtures:load --no-interaction
```

Après une mise à jour depuis une version antérieure à l'étape 15 (ADR 0009), **rechargez les fixtures** : sinon le catalogue répond en erreur 500, car la base contient encore les anciennes valeurs `clarinet` / `piano`, que l'enum ne reconnaît plus.

```bash
docker compose exec php php bin/console doctrine:fixtures:load -n
```

Après une mise à jour depuis une version antérieure à l'étape 22 (ADR 0013, contenu du catalogue traduit), appliquez la migration puis **rechargez les fixtures** : sans rechargement rien ne casse, mais les produits et catégories restent affichés en français dans toutes les langues (les traductions de démo sont lues dans `src/DataFixtures/catalogue_traductions.yaml`).

```bash
docker compose exec php php bin/console doctrine:migrations:migrate -n
docker compose exec php php bin/console doctrine:fixtures:load -n
```

> Comptes de démonstration : en préproduction, ils se chargent avec la procédure de [`vps-preprod.md`](docs/devops/vps-preprod.md) (§ 7), qui fait aussi changer le mot de passe de l'administrateur, car `password` est public. Ne jamais les charger en production.

### Commandes disponibles

- Analyse statique : `docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G --no-progress`

### Raccoucis WSL

```bash
# Docker alias
alias dup='docker compose up -d --build'
alias ddo='docker compose down'
alias uphp='docker compose exec php bash'
```

## Projet instruments de musique

Choix de la famille ou des sortes d'instruments (étape 15, [ADR 0009](docs/architecture/decisions/0009-familles-flute-de-pan-et-bucium.md), 2026-12-09) :

- **Flûtes de Pan** : nai roumain, flûtes andines (siku, antara, zampoña), rondador, syrinx.
- **Buciums** : trompes de berger roumaines (bucium, tulnic, trâmbiță).
- Accessoires et entretien, communs aux deux familles. Boutique : « Souffle des Carpates », nom traduit sur le front et dans les e-mails (en « Breath of the Carpathians », nl « Adem van de Karpaten », ro « Suflul Carpaților » ; clé `brand.name` des catalogues `translations/messages+intl-icu.*.yaml`), back-office en français.

Photos de démonstration : photos libres de Wikimedia Commons, créditées sur la page publique **« Crédits photos »** (http://localhost:8000/fr/credits-photos, lien dans le pied de page, 4 langues). Source unique des crédits : `config/photo_credits.yaml` ; version lisible : [`src/DataFixtures/images/CREDITS.md`](src/DataFixtures/images/CREDITS.md).

Historique : ~~Les Clarinette et Piano~~ (choix de l'étape 0, remplacé à l'étape 15).

## Au-delà du cahier des charges

Le cahier des charges demande les **étapes 0 à 13** (voir [PLAN.md](PLAN.md)) ; la traduction y est « hors périmètre de cette version ». Les **étapes 14 à 22** ont été faites en plus, chacune sur sa branche, avec sa PR, ses tests, son ADR si besoin et sa fiche dans `documentation-dev/` :

| Étape | Ajout |
| --- | --- |
| 14 | Traduction de l'interface (fr, en, nl), langue dans l'URL ([ADR 0008](docs/architecture/decisions/0008-traduction-de-l-interface-et-langue-en-prefixe-d-url.md)) |
| 15 | Nouveaux instruments : flûtes de Pan et buciums ([ADR 0009](docs/architecture/decisions/0009-familles-flute-de-pan-et-bucium.md)) |
| 16 | Langue roumaine et livraison en Roumanie ([ADR 0010](docs/architecture/decisions/0010-langue-roumaine-et-livraison-en-roumanie.md)) |
| 17 | E-mails au client : commande expédiée, remboursée, annulée |
| 18 | Vérification de l'adresse e-mail à l'inscription |
| 19 | Nom de la boutique traduit |
| 20 | Sections « Découvrir » de l'accueil et 5 produits de plus |
| 21 | Page « Crédits photos » et pages d'erreur personnalisées |
| 22 | Contenu du catalogue (produits, catégories) traduit ([ADR 0013](docs/architecture/decisions/0013-traduction-du-contenu-du-catalogue.md)) |

Le code est figé après l'étape 22 (2026-12-11).

## Documentation technique

- [Vue d'ensemble de l'architecture](docs/architecture/overview.md)
- [Stack Docker de développement](docs/devops/docker-setup.md)
- [Intégration continue (GitHub Actions)](docs/devops/github-actions.md)
- [Déploiement de la préproduction sur un VPS](docs/devops/vps-preprod.md)
- [Déploiement de la préproduction avec Dokploy](docs/devops/dokploy-preprod.md)

## Liste des commandes claudes

- [Complètes](https://github.com/WebDevCF2m2026/Cours-Claude-Code-novembre-2026/blob/main/README.md)
- [Résumé](RESUME.md)

## Prérequis à installer

[Prérequis à installer pour le projet](PREREQUIS.md)

## Plan pour bien débuter

[Plan pour débuter](PLAN.md)

# E-Commerce Sandbox (Symfony 7.4 LTS)

**Objectif** : Présentation de deux familles d'instruments de musique (flûtes de Pan et buciums). Ce dépôt contient une plateforme e-commerce factice (sandbox / démonstrateur technique) construite avec **Symfony 7.4 LTS**.
L'objectif est de produire un code de qualité production (architecture propre, typage strict, transactions ACID) tout en simulant les processus externes lourds (paiement, expédition, emails).

**Public cible** : Passionnés de musique et collectionneurs d'instruments rares, vente de flûtes de Pan, de buciums et de leurs accessoires

**Langue du projet** : Ce projet se fait entièrement en français : code (commentaires, messages de validation, noms de commits), documentation, et échanges. L'interface du front existe en quatre langues (ADR 0008 et 0010) : français (langue de référence), anglais, néerlandais et roumain (`/ro/…`, prix `1.234,56 €`). Les catalogues sont dans `translations/*.<locale>.yaml`.

**Stack** : Symfony 7.4 LTS --webapp | PHP 8.5 | MariaDB 11.4 | Docker en development | ImportMap | AssetMapper | Symfony UX.

**Stack Docker de dev** : 

En `WSL` sous Windows 11, utilisation d'images Docker

6 services : `nginx`, `php` (8.5-fpm), `database` (MariaDB 11.4), `phpmyadmin`, `mailer` (Mailpit), `worker` (`messenger:consume async`, à redémarrer après une modification du code). Détail : [docs/devops/docker-setup.md](docs/devops/docker-setup.md).
- **Langage :** PHP 8.5+ (`declare(strict_types=1);` obligatoire en haut de chaque fichier PHP).
- **ORM :** Doctrine ORM 3.x (Migrations obligatoires, aucun `doctrine:schema:update --force`).
- **Front-end :** Twig + **AssetMapper** (zéro Node.js / Webpack) + **Symfony UX** (`ux-twig-component`, `ux-live-component`, `ux-turbo`).
- **Gestion des Images :** `VichUploaderBundle` + `LiipImagineBundle` pour la génération de miniatures, stockées dans `public/uploads/products/`.
- **Back-office :** `EasyAdminBundle` 5.

**Environnements** : dev (Docker local) → préproduction (VPS, déployée à la main ; contrôles par GitHub Actions) | La production se fera dans un second temps.

