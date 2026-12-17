# Audit de sécurité de la préproduction Dokploy (irina.cf2m.tech)

- **Date** : 2026-12-17 11:41
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | orchestration, rédaction de la fiche, mise à jour de la mémoire |
| auditeur-securite | opus (Opus 5.5) | audit en lecture seule de la configuration Dokploy : 0 critique, 2 hautes, 2 moyennes, 6 basses ; `composer audit` sans vulnérabilité |

**Échecs et reprises** : aucun

## Fichier(s) modifié(s)

- `documentation-dev/2026-12-17_11-41_Audit-securite-preproduction-Dokploy.md` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

Aucun code modifié. Constats de l'audit :

- **H1** — `composer dump-env prod` (`docker/php/Dockerfile:63-68`) copie **toutes** les variables du `.env` du contexte dans `.env.local.php`, secrets Dokploy compris (`SF_APP_SECRET`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`), qui restent dans l'image ; la doc (`dokploy-preprod.md:36`) affirme le contraire. Risque lié : `MESSENGER_TRANSPORT_DSN` absent de l'environnement si Dokploy écrase le `.env`. Correctif : `dump-env prod --empty` (ou ne plus l'utiliser), `MESSENGER_TRANSPORT_DSN` dans `x-php-environment`, contrôle de `.env.local.php` dans la procédure.
- **H2** — `fastcgi_pass php:9000` ambigu : nginx est aussi sur `dokploy-network`, partagé avec les autres projets du VPS ; un autre service `php` peut recevoir les requêtes. Correctif : **Isolated Deployment** (et retrait de `dokploy-network`), sinon alias unique pour php.
- **M1** — `TRUSTED_PROXIES=PRIVATE_SUBNETS` : tout conteneur de `dokploy-network` peut forger `X-Forwarded-For` / `-Proto` (contournement des limiteurs). Même correctif qu'H2, sinon IP exacte de Traefik.
- **M2** — mot de passe admin de démo `password` en ligne entre le chargement des fixtures et son changement. Correctif : charger avant d'ajouter le domaine (ou nginx arrêté), changer dans le même bloc, contrôler l'échec de connexion.
- **Basses** : B1 mots de passe en argument de commande (historique, `ps`) ; B2 pas de limites mémoire / processus ni `cap_drop` ; B3 `nginx:1.27-alpine` en fin de vie ; B4 port Mailpit 8025 fixe sur l'hôte ; B5 HSTS court et CSP minimale (connus) ; B6 Auto Deploy sur push = exécution de code sur le VPS (protéger la branche `preprod`).
- Conformes : ports (nginx, MariaDB non publiés, Mailpit sur `127.0.0.1`), `APP_DEBUG=0`, pas de profiler, `www-data`, uploads, cookies `secure: auto`, `trusted_hosts`, aucun secret dans l'historique Git.

## Raison

Passage d'`auditeur-securite` prévu avant le déploiement réel de la préproduction Dokploy (« À faire » de `.claude/MEMORY.md`).

## Vérification

Sans objet (aucun code modifié).

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » et « À faire » mis à jour.

## Message de commit proposé

```
docs: audit de sécurité de la préproduction Dokploy
```
