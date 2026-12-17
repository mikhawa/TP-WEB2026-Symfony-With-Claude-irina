# Variables du service `demo-fixtures` sous Dokploy

- **Date** : 2026-12-17 12:33
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | diagnostic de l'échec du chargement des fixtures sur le VPS, correctif du compose, contrôles, fiche |

**Échecs et reprises** : premier `run --rm demo-fixtures` sur le VPS en échec (`Environment variable not found: "DEFAULT_URI"`), avant la purge de la base ; relance donnée avec des `-e` en attendant le correctif.

## Fichier(s) modifié(s)

- `compose.dokploy.yaml` — modifié
- `documentation-dev/2026-12-17_12-33_Variables-demo-fixtures-Dokploy.md` — créé

## Résumé des changements

- Constat : Dokploy **remplace le `.env` versionné** par le sien (variables de l'onglet Environment). Le service `demo-fixtures` (APP_ENV=dev, copie du dépôt) n'avait donc plus `DEFAULT_URI`, `MESSENGER_TRANSPORT_DSN`, `MAILER_DSN`, `APP_SHARE_DIR`, `TRUSTED_PROXIES`. L'application (php, worker, migrate) n'est pas concernée : le compose fixe ses variables (correctif H1).
- `demo-fixtures` reçoit désormais ces variables dans son `environment` (`DEFAULT_URI` dérivé de `SERVER_NAME`, `MAILER_DSN=null://null`, `SHOP_EMAIL` et `TRUSTED_HOSTS` repris de l'onglet Environment).

## Raison

Chargement des données de démo du premier déploiement de https://irina.cf2m.tech/.

## Vérification

Sans `verificateur` complet (seul un fichier compose modifié) : `docker compose --profile demo config -q` OK avec un env factice ; `bin/phpunit tests/Unit/Config` OK (12 tests, dont le garde-fou du DSN Messenger Doctrine, qui couvre aussi `demo-fixtures`).

## Mémoire

Inchangé.

## Message de commit proposé

```
fix: variables de l'environnement dev pour demo-fixtures sous Dokploy
```
