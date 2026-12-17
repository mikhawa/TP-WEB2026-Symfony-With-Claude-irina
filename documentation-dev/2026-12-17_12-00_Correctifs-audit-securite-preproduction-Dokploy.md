# Correctifs de l'audit de sécurité de la préproduction Dokploy

- **Date** : 2026-12-17 12:00
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | orchestration, rédaction de la fiche, mise à jour de la mémoire |
| devops | sonnet (Sonnet 5.5) | correctifs H1, H2, M1, M2, B1, B3 (Dockerfile, template nginx prod, compose Dokploy et prod, docs) ; build des cibles `prod` et `nginx-dokploy` contrôlé avec des valeurs témoins |
| verificateur | haiku (Haiku 5.5) | ÉCHEC : 1 test sur 936 (`testLaPreproductionNeSurchargePasLeDsn`) contredit l'ajout de `MESSENGER_TRANSPORT_DSN` dans `compose.prod.yaml` ; linters et `compose config` OK |
| testeur | sonnet (Sonnet 5.5) | garde-fou réécrit : `testLesFichiersComposeDeProductionGardentLeTransportDoctrine` (compose prod et Dokploy, valeur Doctrine exigée) ; essai négatif `redis://` en échec comme attendu |
| verificateur | haiku (Haiku 5.5) | OK : linters, 937 tests / 14005 assertions, PHPStan sur le test modifié |

**Échecs et reprises** :
- Premier passage de `verificateur` en ÉCHEC (test garde-fou de l'ADR 0011 §4 non adapté), repris par `testeur`.
- Les valeurs témoins de `devops` (`APP_SECRET=CANARI_SECRET`, `DB_PASSWORD=CANARI_DB`) ont été embarquées dans le commit utilisateur `97b45a4` (« deplace Dockers files », non poussé) ; retirées de l'arbre de travail (`.env` modifié), à corriger par `git commit --amend` ou un commit de suite. Un `.env.local` de test a été créé puis supprimé par `devops`.

## Fichier(s) modifié(s)

- `docker/php/Dockerfile` — modifié (déjà dans `97b45a4`)
- `docker/nginx/prod/default.conf.template` — modifié (déjà dans `97b45a4`)
- `compose.dokploy.yaml` — modifié (déjà dans `97b45a4`)
- `compose.prod.yaml` — modifié (déjà dans `97b45a4`)
- `.env` — modifié (retrait des deux lignes témoins)
- `docs/devops/dokploy-preprod.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `tests/Unit/Config/TransportEmailsTransactionnelTest.php` — modifié
- `documentation-dev/2026-12-17_12-00_Correctifs-audit-securite-preproduction-Dokploy.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- **H1** : `rm -f .env .env.local .env.*.local .env.local.php && composer dump-env prod --empty` ; `.env.local.php` de l'image ne contient plus que `APP_ENV=prod` (vérifié par build). `MESSENGER_TRANSPORT_DSN: "doctrine://default?auto_setup=0"` ajouté à `x-php-environment` de `compose.dokploy.yaml` et `compose.prod.yaml` (seule variable manquante au runtime) ; variables factices de build complétées. Contrôle `docker run --rm souffle-dokploy-php cat .env.local.php` ajouté à la procédure.
- **H2 + M1** : `dokploy-network` retiré de `compose.dokploy.yaml` ; **Isolated Deployment** exigé dans la doc. `fastcgi_pass ${PHP_UPSTREAM}:9000` (défaut `php` dans l'image, `NGINX_ENVSUBST_FILTER=^(SERVER_NAME|PHP_UPSTREAM)$`) ; en Dokploy, alias réseau unique `souffle-irina-php`.
- **M2 + B1** : procédure de démo réordonnée (fixtures et nouveau mot de passe admin avant l'ajout du domaine, contrôle que `password` échoue) ; `read -s` et `MYSQL_PWD` au lieu de mots de passe en argument.
- **B3** : `nginx:1.28-alpine`.
- Garde-fou ADR 0011 §4 adapté : le DSN doit être Doctrine en dur dans les compose de production.
- Non traité (risque faible, signalé) : `.env` non exclu de `.dockerignore`, donc présent dans une couche intermédiaire du cache de build sur le VPS ; B2, B4, B5, B6.

## Raison

Suites de l'audit `documentation-dev/2026-12-17_11-41_Audit-securite-preproduction-Dokploy.md`, demandées par l'utilisateur avant le déploiement réel.

## Vérification

`verificateur` : **OK** (après reprise) — `lint:container`, `lint:twig`, `lint:yaml` OK ; PHPUnit 937 tests, 14005 assertions ; PHPStan sans erreur sur le test modifié. Démarrage complet de la stack prod non rejoué (à confirmer au déploiement).

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » et « À faire » mis à jour.

## Message de commit proposé

```
fix: préproduction Dokploy sans secret dans l'image, réseau isolé et mot de passe de démo
```
