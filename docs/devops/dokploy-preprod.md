# Préproduction avec Dokploy (https://irina.cf2m.tech/)

Ce document décrit le déploiement de la préproduction par **Dokploy** (service « Docker Compose » branché sur le dépôt Git). Il est indépendant de la procédure « VPS classique » ([`vps-preprod.md`](vps-preprod.md)), qui reste valable avec `compose.prod.yaml`.

**État : préparé et validé en local, pas encore déployé sur un vrai serveur Dokploy** (voir § 11 pour ce qui n'a pas pu être vérifié). Le déploiement ne doit intervenir qu'après un passage d'`auditeur-securite`.

Fichiers concernés : `compose.dokploy.yaml` (stack), `docker/php/Dockerfile` (cibles `prod`, `nginx-dokploy`, `dev`), `docker/nginx/prod/default.conf.template`, `docker/nginx/prod/real-ip.conf` (VPS classique), `docker/nginx/prod/real-ip-private.conf` (Dokploy), `docker/nginx/prod/hsts.conf`.

## 1. Architecture

```
Internet --443--> Traefik (Dokploy, TLS Let's Encrypt) --réseau isolé de la stack--> nginx:80 --> php-fpm:9000
                                                                              |             |
                                                                           volumes     database (MariaDB)
                                                                  worker (Messenger) --> mailer (Mailpit)
```

| Service | Rôle |
|---|---|
| `nginx` | image `nginx-dokploy` ; seul service joint par Traefik (par le réseau isolé créé par Dokploy) ; aucun port publié ; joint php par l'alias `souffle-irina-php` |
| `php` | image `prod` (code embarqué, sans Composer) |
| `migrate` | **one-shot** : `doctrine:migrations:migrate` à chaque déploiement, avant `php`, `nginx` et `worker` |
| `worker` | `messenger:consume async` (e-mails), même image que `php`, recréé à chaque déploiement |
| `database` | MariaDB 11.4, aucun port publié |
| `mailer` | Mailpit : capture tous les e-mails, aucun ne sort (interface : § 9) |
| `demo-fixtures` | profil `demo` : **jamais** lancé par le déploiement, données de démo (§ 8) |

Volumes nommés persistants (préfixés par le nom de projet Compose de Dokploy) : `database_data`, `uploads_data` (images produit), `media_cache_data` (miniatures, régénérables), `sessions_data`, `logs_data`, `mailpit_data`.

Choix de conception :

- **Pas de `container_name`, pas de nom de projet, pas de sous-réseau fixe** : Dokploy impose le nom du projet Compose et plusieurs applications se partagent l'hôte.
- **Isolated Deployment (Dokploy) et aucun réseau externe** : `compose.dokploy.yaml` ne déclare plus `dokploy-network`. Ce réseau est partagé par tous les projets de l'hôte : y mettre nginx permettrait à un autre projet d'usurper le nom `php` (nginx enverrait alors les requêtes à son service) et à n'importe quel conteneur de forger `X-Forwarded-*` (les plages privées sont de confiance). **Isolated Deployment** fait créer à Dokploy un réseau propre à la stack et y raccorde Traefik : seuls les services de la stack et Traefik s'y trouvent.
- **Alias réseau unique pour php** : en défense en profondeur, `php` porte l'alias `souffle-irina-php` et nginx le vise (`PHP_UPSTREAM`, substitué dans `default.conf.template` ; valeur par défaut `php` pour `compose.prod.yaml`).
- **Proxy de confiance** : l'adresse de Traefik sur le réseau isolé n'est pas connue d'avance. Symfony reçoit `TRUSTED_PROXIES=PRIVATE_SUBNETS` (plages privées) et nginx accepte les plages privées (`real-ip-private.conf`). Comme le réseau est isolé, seuls Traefik et la stack peuvent joindre nginx. Pour resserrer : relever l'IP de Traefik sur ce réseau (§ 11) et la mettre dans `TRUSTED_PROXIES` ; `set_real_ip_from` se resserre en modifiant `real-ip-private.conf`, puis `docker compose build nginx`.
- **HTTPS** : Traefik termine TLS et envoie `X-Forwarded-Proto: https` ; Symfony fait confiance à cet en-tête (cookies `Secure`, URL en https) et nginx émet alors `Strict-Transport-Security: max-age=300`. Les URL absolues (e-mails, `hreflang`) viennent de `DEFAULT_URI=https://<SERVER_NAME>`.
- **Aucun secret dans l'image** : le `.env` écrit par Dokploy se trouve dans le contexte de build. Le Dockerfile supprime tous les `.env*`, puis lance `composer dump-env prod --empty` : le `.env.local.php` de l'image ne contient que `APP_ENV=prod` et aucune valeur d'un `.env` n'est compilée. Toute la configuration vient de l'environnement d'exécution (`x-php-environment`, y compris `MESSENGER_TRANSPORT_DSN`). Contrôle à chaque déploiement : § 5.

## 2. Prérequis

- Un VPS avec Dokploy installé (Traefik actif sur 80/443), pare-feu : 22, 80, 443 (et 3000 pour l'interface Dokploy, idéalement restreinte). Aucun autre port.
- **DNS** : un enregistrement `A` (et `AAAA` si IPv6) `irina.cf2m.tech` vers l'IP publique du VPS, propagé **avant** de demander le certificat (Let's Encrypt valide par le port 80).
- Dépôt Git accessible par Dokploy (public, ou clé de déploiement / GitHub App configurée dans Dokploy).
- Branche à déployer : `preprod`.

## 3. Variables d'environnement (onglet Environment)

À saisir dans l'onglet **Environment** du service Dokploy (Dokploy les écrit dans un fichier `.env` à côté du compose, que Compose lit pour les `${VAR}`). **Jamais commitées.** Générer les secrets sur le poste :

```bash
openssl rand -hex 32    # une valeur différente pour SF_APP_SECRET, DB_PASSWORD et DB_ROOT_PASSWORD
```

| Variable | Obligatoire | Exemple / valeur | Rôle |
|---|---|---|---|
| `SF_APP_SECRET` | oui | sortie de `openssl rand -hex 32` | secret Symfony (jetons CSRF, signatures de liens) |
| `DB_NAME` | oui | `app` | nom de la base |
| `DB_USER` | oui | `app` | utilisateur applicatif |
| `DB_PASSWORD` | oui | sortie de `openssl rand -hex 32` | mot de passe applicatif |
| `DB_ROOT_PASSWORD` | oui | sortie de `openssl rand -hex 32` | mot de passe root de MariaDB (sauvegardes) |
| `SERVER_NAME` | oui | `irina.cf2m.tech` | nom d'hôte servi par nginx et base de `DEFAULT_URI` (`https://irina.cf2m.tech`) |
| `TRUSTED_HOSTS` | oui | `'^irina\.cf2m\.tech$'` | regex **ancrée** des hôtes acceptés, entre quotes simples |
| `SHOP_EMAIL` | oui | `boutique@irina.cf2m.tech` | expéditeur des e-mails (n'a pas besoin d'exister : Mailpit capture tout) |
| `TRUSTED_PROXIES` | non | défaut `PRIVATE_SUBNETS` | à préciser seulement pour resserrer (IP de Traefik) |
| `MAILPIT_PORT` | non | défaut `8025` | port **local** (127.0.0.1) de l'interface Mailpit |

Une variable obligatoire absente fait échouer le déploiement avec un message explicite (`${VAR:?}`). Ne **pas** définir `APP_ENV`, `APP_DEBUG`, `DATABASE_URL`, `MAILER_DSN` : le compose les fixe. Il fixe aussi `MATOMO_SITE_ID` (`5`), qui active le suivi d'audience Matomo (`matomo.cf2m.tech`) sur toutes les pages, back-office compris ; sans cette variable (dev, tests, `compose.prod.yaml`), aucun code de suivi n'est rendu.

## 4. Création du service dans Dokploy

1. **Project** : créer un projet (ex. « Souffle des Carpates »).
2. Dans le projet : **Create Service > Compose**.
3. Onglet **General** :
   - *Compose Type* : **Docker Compose** (pas Stack).
   - *Source* : **Git** (ou GitHub si l'application GitHub de Dokploy est configurée) : URL du dépôt, branche `preprod`.
   - *Compose Path* : `./compose.dokploy.yaml`. Si Dokploy ignore ce champ (la commande du journal affiche encore `-f ./docker-compose.yml`, erreur « Compose file not found »), laisser la valeur par défaut : le dépôt contient un **lien symbolique `docker-compose.yml` → `compose.dokploy.yaml`**, la stack reste définie dans un seul fichier. En dev, `docker compose` sans `-f` continue d'utiliser `compose.yaml` (avertissement « Found multiple config files… Using compose.yaml », sans conséquence).
   - **Isolated Deployment : activé** (obligatoire : réseau propre à la stack, voir § 1 ; sans lui, nginx et php seraient sur le réseau par défaut sans Traefik, ou il faudrait exposer `dokploy-network` aux autres projets). Laisser **Randomize Compose** désactivé (il renomme services et volumes).
4. Onglet **Environment** : coller les variables du § 3.
5. Onglet **Domains** : **Add domain** :
   - *Service Name* : `nginx` ; *Host* : `irina.cf2m.tech` ; *Container Port* : `80` ;
   - *HTTPS* : activé ; *Certificate* : **Let's Encrypt**.
6. Facultatif : onglet **Deployments**, activer l'*Auto Deploy* (webhook Git) pour redéployer à chaque push sur `preprod`.

## 5. Premier déploiement

Cliquer sur **Deploy**. Dokploy exécute l'équivalent de `docker compose -p <nom> -f compose.dokploy.yaml up -d --build`. Ordre effectif : build des images (3 à 5 minutes la première fois) → `database` (healthy) → **`migrate`** (crée le schéma sur la base vide) → `php` (healthy) → `nginx`, `worker`.

Si `migrate` échoue, le déploiement s'arrête et les services dépendants ne démarrent pas : lire ses journaux (onglet **Logs**, service `migrate`). Le `worker` ne redémarre donc jamais en boucle faute de tables.

**Contrôle de l'image (à faire après chaque build, avant d'ouvrir le domaine)** : l'image `php` ne doit contenir aucun secret.

```bash
docker run --rm souffle-dokploy-php cat .env.local.php     # seulement 'APP_ENV' => 'prod'
docker run --rm souffle-dokploy-php sh -c 'ls -a | grep "^.env"'   # seulement .env.local.php
```

Le nom de l'image est celui de `image:` dans le compose (`docker images | grep souffle`). Si une valeur apparaît dans `.env.local.php`, ne pas ouvrir le site : corriger, puis régénérer **tous** les secrets (`SF_APP_SECRET`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`).

Le certificat Let's Encrypt est émis à la première requête HTTPS sur le domaine (quelques secondes à une minute).

## 6. Vérifications

Depuis un poste quelconque :

```bash
curl -sI https://irina.cf2m.tech/fr          # HTTP/2 200, Strict-Transport-Security: max-age=300, pas de Server détaillé ni X-Powered-By
curl -sI https://irina.cf2m.tech/            # 302 vers /fr (ou /en, /nl, /ro selon Accept-Language)
curl -sI http://irina.cf2m.tech/fr           # redirection vers https (Traefik)
```

Sur le VPS (le nom du projet se lit dans Dokploy ou par `docker ps --format '{{.Names}}'`) :

```bash
docker ps --filter name=<projet>           # tous « Up », aucun « Restarting » ; migrate « Exited (0) »
docker logs --tail 30 <projet>-nginx-1     # l'IP en début de ligne est celle du navigateur, pas 172.x / 10.x
docker logs --tail 30 <projet>-worker-1    # pas d'erreur SQL en boucle
```

Dans un navigateur : `/fr/catalogue` ; inscription d'un compte (`/fr/inscription`) ; **l'e-mail de vérification apparaît dans Mailpit** (§ 9) avec un lien en `https://irina.cf2m.tech/...` ; après connexion, cookie `PHPSESSID` avec `Secure`, `HttpOnly`, `SameSite=Lax` (outils de développement). Si les liens sont en `http` ou le cookie sans `Secure`, `TRUSTED_PROXIES` ne couvre pas l'adresse de Traefik.

Test d'une commande complète : compte de démo `client@example.com` (§ 8) → panier → commande → « Simuler un succès » → e-mail de confirmation dans Mailpit.

## 7. Mises à jour

Pousser sur `preprod` puis **Deploy** (ou *Auto Deploy*). Chaque déploiement reconstruit les images, rejoue `migrate` (sans effet s'il n'y a pas de migration), recrée `php`, `nginx` et `worker` avec la nouvelle image. Les volumes sont conservés. **Faire une sauvegarde de la base (§ 10) avant tout déploiement qui contient une migration.**

Ne jamais recharger les données de démo lors d'une mise à jour (elles vident la base). Si les filtres de miniatures ont changé : `docker exec <projet>-php-1 php bin/console liip:imagine:cache:remove`.

Retour arrière : redéployer le commit précédent (Dokploy permet de choisir la branche/le commit) ; si une migration a été appliquée, restaurer d'abord la sauvegarde (§ 10).

**Attention** : supprimer le service dans Dokploy avec l'option de suppression des volumes, ou `docker compose down -v`, **détruit la base, les images produit et les sessions**.

## 8. Données et comptes de démo (premier déploiement seulement)

Choix retenu : charger les 27 produits, les comptes et les commandes fictives **une seule fois, à la main**, après le premier déploiement. Les fixtures sont des dépendances de développement, absentes de l'image de production : le service `demo-fixtures` (profil `demo`, jamais démarré par Dokploy) utilise la cible `dev` du Dockerfile sur une copie du dépôt. **Le chargement vide d'abord toutes les tables** : jamais sur une base qui contient des données à garder.

**Ordre impératif : charger les données et changer le mot de passe administrateur AVANT d'ajouter le domaine dans Dokploy** (§ 4, étape 5), ou avec le service `nginx` arrêté pendant l'opération (`docker stop <projet>-nginx-1`, puis `docker start`). Sans cela, le compte `admin@example.com` / `password` (mot de passe public) est joignable depuis Internet entre le chargement et le changement. Lors du premier déploiement : déployer sans domaine, faire ce § 8 en entier, puis ajouter le domaine.

Sur le VPS, se placer dans le dossier du déploiement (retrouvé depuis un conteneur du projet) :

```bash
CID=$(docker ps -q --filter label=com.docker.compose.service=nginx --filter name=<projet> | head -1)
cd "$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.working_dir"}}' "$CID")"
PROJET=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$CID")

docker compose -p "$PROJET" -f compose.dokploy.yaml --profile demo run --rm demo-fixtures
docker rmi souffle-dokploy-outils      # image outil, facultatif
```

Résultat attendu : `> purging database` puis `> loading App\DataFixtures\AppFixtures` (environ 30 secondes, téléchargement des dépendances Composer). Le fichier `.env` écrit par Dokploy est dans ce dossier : Compose le lit.

Comptes créés, mot de passe commun **`password`** (public : il figure dans le README) :

| E-mail | Rôle |
|---|---|
| `admin@example.com` | `ROLE_ADMIN` (accès à `/admin`) |
| `client@example.com` | client, adresse vérifiée, déjà des commandes |
| `lea.dubois@example.com`, `marc.lefevre@example.com`, `sofia.janssens@example.com`, `ioana.popescu@example.com` | clients, adresses vérifiées |
| `nouveau@example.com` | adresse **non vérifiée** : connexion possible, commande refusée tant que le lien n'est pas ouvert |

**Changer tout de suite, dans le même bloc de commandes, le mot de passe de l'administrateur** (aucune page ne le permet ; le hachage est fait par la console de l'image de production). Le mot de passe n'est jamais passé en argument de commande (il apparaîtrait dans `ps` et l'historique) : il est lu au clavier et transmis au conteneur par l'environnement (`HISTCONTROL=ignorespace` en plus, par prudence).

```bash
HISTCONTROL=ignorespace                      # une commande précédée d'un espace n'entre pas dans l'historique
read -r -s -p "Nouveau mot de passe admin : " NEWPW; echo
export NEWPW                                 # transmis à docker par `-e NEWPW` (sans valeur) : absent de la ligne de commande
PHP=$(docker ps -q --filter label=com.docker.compose.service=php --filter name=$PROJET | head -1)
DBC=$(docker ps -q --filter label=com.docker.compose.service=database --filter name=$PROJET | head -1)
HASH=$(docker exec -e NEWPW "$PHP" sh -c 'php bin/console security:hash-password "$NEWPW" "App\\Entity\\User" -n' | awk '/Password hash/ {print $3}')
unset NEWPW
case "$HASH" in '$2y$'*|'$argon2'*) ;; *) echo "Hachage invalide, arrêt"; false ;; esac
# Le hachage passe par l'entrée standard (jamais en argument) ; MYSQL_PWD évite -p"…" dans la ligne de commande
docker exec -i "$DBC" sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"' \
  <<< "UPDATE \`user\` SET password = '$HASH' WHERE email = 'admin@example.com';"
unset HASH
```

Contrôle obligatoire : la connexion `admin@example.com` / `password` doit **échouer** et la nouvelle réussir (à faire dès l'ajout du domaine, § 4 étape 5). Avant cela, vérifier le hachage en base : `docker exec -i "$DBC" sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE" -N' <<< "SELECT LEFT(password, 4) FROM \`user\` WHERE email = 'admin@example.com';"` doit afficher `$2y$` ou `$arg`.

Pour débloquer `nouveau@example.com` sans e-mail : `UPDATE \`user\` SET email_verified_at = NOW() WHERE email = 'nouveau@example.com';` (même méthode, avec `MYSQL_PWD`).

## 9. Accès à Mailpit

Aucun e-mail réel ne part : `MAILER_DSN` vaut `smtp://mailer:1025` (fixé dans le compose). L'interface web de Mailpit **n'a pas d'authentification** ; elle n'est donc **pas** exposée par Traefik. Solution retenue, la plus simple et la plus sûre : le port 8025 n'est publié que sur l'interface locale du VPS (`127.0.0.1:8025`), donc invisible d'Internet, et se consulte par tunnel SSH :

```bash
ssh -L 8025:127.0.0.1:8025 utilisateur@vps      # puis http://localhost:8025 sur le poste
```

(autre port local : variable `MAILPIT_PORT`). Alternative sans tunnel, non retenue : un second domaine (ex. `mail.irina.cf2m.tech`) sur le service `mailer` port 8025 avec un middleware Traefik `basicauth` ; plus de configuration et une surface d'attaque exposée. Les messages sont conservés dans le volume `mailpit_data`.

## 10. Sauvegarde et restauration de la base

```bash
DB=$(docker ps -q --filter label=com.docker.compose.service=database --filter name=<projet> | head -1)
docker exec "$DB" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb-dump -uroot --single-transaction --routines --all-databases' | gzip > sauvegarde-$(date +%F-%H%M).sql.gz

# Restauration (écrase les bases présentes dans la sauvegarde)
gunzip -c sauvegarde-AAAA-MM-JJ-HHMM.sql.gz | docker exec -i "$DB" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot'
```

Images produit : volume `<projet>_uploads_data` (`docker run --rm -v <projet>_uploads_data:/data:ro -v "$PWD":/backup alpine tar czf /backup/uploads-$(date +%F).tgz -C /data .`). Les miniatures se régénèrent. Dokploy propose aussi des sauvegardes planifiées pour ses bases gérées ; ici la base est un service du compose, donc sauvegarde par les commandes ci-dessus (cron sur le VPS).

## 11. Validé en local / non vérifié

**Validé en local après les correctifs d'audit (2026-12-17)** : `docker compose config` des trois fichiers ; build des cibles `prod` et `nginx-dokploy` avec un `.env` et un `.env.local` contenant des valeurs témoins : `.env.local.php` ne contient que `APP_ENV`, aucun `.env*` hors lui, aucune valeur témoin dans l'image ; nginx 1.28 ; `fastcgi_pass` substitué par `PHP_UPSTREAM`. Non rejoué : la stack complète avec Isolated Deployment (propre à Dokploy).

**Validé en local avant l'audit** (stack lancée sous le nom de projet `souffle-dokploy-test` avec un réseau `dokploy-network` temporaire, puis supprimée avec ses volumes) : `docker compose config` ; build des 3 images ; enchaînement `database` → `migrate` → `php` → `nginx` / `worker` ; second `up -d --build` (migrate rejoué sans erreur) ; `/fr` en 200 via nginx depuis un conteneur simulant Traefik (Host, `X-Forwarded-Proto: https`, `X-Forwarded-For`) ; HSTS présent ; IP cliente réelle dans les journaux nginx ; `Request::isSecure()` vrai depuis une IP privée et faux depuis une IP publique avec `PRIVATE_SUBNETS` ; Host inconnu coupé (444) ; liens `hreflang` en `https://irina.cf2m.tech` ; e-mail reçu dans Mailpit par le worker ; chargement des fixtures par `demo-fixtures` ; `.env` absent de l'image `prod` ; configuration nginx de `compose.prod.yaml` toujours valide (`nginx -t`).

**Non vérifié (dépend du vrai serveur Dokploy)** :

- l'émission du certificat Let's Encrypt et le routage réel par Traefik (labels générés par Dokploy) ;
- le comportement de Dokploy en **Isolated Deployment** : réseau créé (`docker network ls`, nom proche de celui du projet), Traefik raccordé à ce réseau, services nginx et php dessus avec l'alias `souffle-irina-php`, et profil `demo` ignoré par le déploiement. Dans l'interface (onglet Domains / *Advanced*) et dans les labels du conteneur nginx (`docker inspect`), vérifier que le label `traefik.docker.network` désigne **le réseau isolé** et non `dokploy-network` (le fichier du dépôt n'en pose aucun, Dokploy le génère) ;
- l'emplacement du `.env` écrit par Dokploy et le dossier de travail (`/etc/dokploy/compose/<nom>/code`) : la procédure du § 8 les retrouve par les étiquettes Docker plutôt que de les supposer ;
- l'adresse réelle de Traefik vue par nginx : `docker network inspect <réseau isolé>` (conteneur `dokploy-traefik`) ou journaux nginx (§ 6) ; puis resserrer `TRUSTED_PROXIES` (variable Dokploy) et `set_real_ip_from` (`real-ip-private.conf`) sur cette IP ou ce sous-réseau ;
- **aucun autre conteneur ne répond au nom `php`** et php n'est joignable que par l'alias : depuis nginx, `docker exec <projet>-nginx-1 getent hosts php souffle-irina-php` ; seul l'alias doit répondre avec l'IP du conteneur php du projet (`php` peut répondre aussi, avec la même IP, mais jamais avec celle d'un autre projet) ; `docker network inspect <réseau isolé>` ne doit lister que les conteneurs de la stack et Traefik ;
- `docker network inspect dokploy-network` ne doit plus contenir le conteneur nginx de cette stack ;
- le serveur HTTP/2, la redirection http vers https et le cookie `Secure` de bout en bout.
