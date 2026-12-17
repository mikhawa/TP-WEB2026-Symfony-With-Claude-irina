# Déploiement sur le VPS de préproduction

**État : prêt à déployer, pas encore déployé.** Le déploiement est fait par le formateur sur son propre VPS, en suivant ce document de haut en bas, sans autre aide. L'état à déployer est la branche `main` (dernier état audité par `auditeur-securite` : étape 18). Les commandes de ce document ont été relues par rapport aux fichiers du dépôt ; la procédure de chargement des données de démo (§ 7) a été essayée sur une base jetable.

Variante avec Dokploy (Traefik, Let's Encrypt, migrations automatiques) : voir [`dokploy-preprod.md`](dokploy-preprod.md).

Fichiers concernés : `compose.prod.yaml` (stack autonome, projet Compose `ecommerce-preprod`), `docker/php/Dockerfile` (cibles `prod`, `nginx-prod` et `dev`), `docker/php/php.prod.ini`, `docker/nginx/prod/default.conf.template`, `docker/nginx/prod/hsts.conf`, `docker/nginx/security-headers.conf`, `.dockerignore`.

## 0. En bref

1. VPS avec Docker, un nom de domaine qui pointe dessus, un reverse proxy HTTPS (§ 1, § 4).
2. Cloner le dépôt, écrire `.env.prod.local` (§ 3).
3. Choisir comment voir les e-mails (§ 5 ; le plus simple pour une démonstration : Mailpit sur le VPS).
4. `build` → base prête → **migrations** → données de démo (facultatif) → `up -d` (§ 6). Les migrations passent **avant** le démarrage du worker, sinon il redémarre en boucle.
5. Vérifier (§ 8).

## 1. Prérequis du VPS

- Linux à jour, Docker Engine et plugin Compose v2 (`docker compose version`) ; utilisateur de déploiement non root membre du groupe `docker` ; `git` ; environ 4 Go de disque libre (images et build) et 2 Go de RAM.
- Pare-feu : seuls 22 (SSH, idéalement par clé uniquement), 80 et 443 (reverse proxy) ouverts. **Aucun autre port** : ni 8000 (nginx de la stack), ni 3306, ni phpMyAdmin, ni Mailpit (8025). La stack ne publie d'ailleurs que sur `127.0.0.1`.
- Un nom de domaine (ex. `preprod.example.com`) dont l'enregistrement DNS A/AAAA pointe vers le VPS.
- Un **reverse proxy HTTPS sur l'hôte** (Caddy, nginx de l'hôte ; exemples au § 4) qui termine TLS et transmet vers `127.0.0.1:8000`.
- Pour les e-mails : un relais SMTP réel, **ou** Mailpit lancé à côté de la stack (§ 5).

## 2. Architecture déployée

| Service | Image | Rôle |
|---|---|---|
| `nginx` | cible `nginx-prod` (`nginx:1.27-alpine` + `public/` compilé) | Publié **uniquement sur `127.0.0.1:${NGINX_PORT:-8000}`**. Sert assets, uploads, miniatures ; délègue le PHP à `php:9000`. |
| `php` | cible `prod` (code, dépendances `--no-dev` et cache embarqués) | PHP-FPM, utilisateur `www-data`, OPcache sans revalidation + préchargement. Ni Composer ni git. |
| `worker` | même image que `php` (`ecommerce-preprod-php`) | `messenger:consume async --time-limit=3600 --memory-limit=128M --limit=500 -v` : envoie les e-mails mis en file. Relancé par `restart: unless-stopped` (redémarrage normal toutes les heures au plus). |
| `database` | `mariadb:11.4` | Aucun port publié, pas de base de test. |

Pas de phpMyAdmin ni de Mailpit dans `compose.prod.yaml`. Réseau Docker `ecommerce-preprod_default` au sous-réseau fixe `172.30.0.0/24` : la passerelle `172.30.0.1` est l'adresse source sous laquelle nginx voit le reverse proxy de l'hôte.

Volumes nommés persistants (préfixés `ecommerce-preprod_`) : `database_data`, `sessions_data` (**`var/share` entier** : les sessions sont dans `var/share/prod/sessions`), `logs_data` (`var/log`), `uploads_data` (`public/uploads/products`, monté `:ro` dans nginx), `media_cache_data` (`public/media/cache`, `:ro` dans nginx). Le conteneur `php` est le premier à monter ces volumes : ils sont créés avec les droits de `www-data`.

nginx (`default.conf.template`) : `server_tokens off` ; serveur par défaut qui coupe sans réponse (`return 444`) toute requête dont le `Host` n'est pas `SERVER_NAME` ; `client_max_body_size 3M` ; HSTS `max-age=300` (sans `includeSubDomains` ni `preload`) émis seulement si `X-Forwarded-Proto: https` ; `set_real_ip_from 172.30.0.1` (fichier `docker/nginx/prod/real-ip.conf`, inclus par le gabarit ; journaux nginx avec la vraie IP client) ; `/healthz` répond 200 pour le healthcheck.

## 3. Variables d'environnement et secrets

Aucun secret n'est versionné ni embarqué dans l'image. `compose.prod.yaml` n'a **aucune valeur par défaut** pour les secrets : une variable obligatoire absente fait échouer `docker compose` (`${VAR:?...}`). L'image ne contient aucune valeur d'un fichier `.env` : le Dockerfile supprime les `.env*` puis lance `composer dump-env prod --empty` (`.env.local.php` ne contient que `APP_ENV=prod`) ; toute la configuration vient de l'environnement fixé par `compose.prod.yaml`. Contrôle : `docker run --rm ecommerce-preprod-php cat .env.local.php`.

### 3.1 Variables à définir

| Variable | Obligatoire | Exemple | Rôle |
|---|---|---|---|
| `APP_SECRET` | oui | `openssl rand -hex 32` | Secret Symfony (CSRF, « se souvenir de moi », liens signés de vérification d'e-mail). |
| `DB_NAME` | oui | `app` | Nom de la base MariaDB (créée au premier démarrage). |
| `DB_USER` | oui | `app` | Utilisateur MariaDB de l'application. |
| `DB_PASSWORD` | oui | `openssl rand -hex 32` | Mot de passe de `DB_USER`. Hexadécimal : aucun caractère à encoder dans une URL. |
| `DB_ROOT_PASSWORD` | oui | `openssl rand -hex 32` | Mot de passe root MariaDB (sauvegardes). |
| `MAILER_DSN` | oui | `smtp://mailer:1025` (Mailpit, § 5) ou `smtp://utilisateur:motdepasse@smtp.example.net:587` | Transport des e-mails. `null://null` est accepté mais jette tous les e-mails. |
| `TRUSTED_HOSTS` | oui | `'^preprod\.example\.com$'` | Regex **ancrée** (`^…$`) du nom d'hôte public, **entre quotes simples**, points échappés. **Exacte, jamais `.*`** : les liens de vérification d'adresse e-mail sont construits avec l'hôte de la requête (ADR 0012, audit étape 18, B1) ; une valeur trop large permettrait de faire envoyer par la boutique un e-mail dont le lien pointe vers un autre site. Plusieurs noms : `'^(www\.)?example\.com$'`. |
| `DEFAULT_URI` | oui | `https://preprod.example.com` | URL publique, sans `/` final, pour les URL générées hors requête (console, worker). |
| `SHOP_EMAIL` | oui | `boutique@preprod.example.com` | Expéditeur des e-mails et destinataire des notifications admin. Avec un vrai SMTP, une adresse que le relais accepte d'envoyer. |
| `SERVER_NAME` | oui | `preprod.example.com` | Nom d'hôte servi par nginx, sans schéma ni port (même nom que `TRUSTED_HOSTS` ; plusieurs noms séparés par une espace). |
| `TRUSTED_PROXIES` | non (défaut `172.30.0.1`) | `172.30.0.1` | IP du reverse proxy vue par la stack. **Ne pas élargir** (ni `0.0.0.0/0`, ni `REMOTE_ADDR`). Sans la bonne valeur : cookies sans `Secure`, URL en `http`, limiteurs de débit partagés par tous les clients. |
| `NGINX_PORT` | non (défaut `8000`) | `8000` | Port local (`127.0.0.1`) de nginx, à changer s'il est déjà pris sur le VPS. |

### 3.2 À ne pas définir

- `DATABASE_URL` : construite par `compose.prod.yaml` à partir de `DB_*` (hôte `database`, MariaDB 11.4).
- `APP_ENV` / `APP_DEBUG` : fixés à `prod` / `0` par l'image et le compose.
- `MESSENGER_TRANSPORT_DSN` : fixé par `compose.prod.yaml` (plus aucun `.env` dans l'image) à `doctrine://default?auto_setup=0`, table `messenger_messages` créée par les migrations. Ne pas le remplacer (invariant de l'ADR 0011 : e-mails écrits dans la même transaction que la commande).
- **`DELIVERY_COUNTRIES` n'est pas une variable d'environnement** : c'est la constante PHP `CheckoutData::DELIVERY_COUNTRIES` (FR, BE, LU, NL, RO), modifiable seulement dans le code.

### 3.3 Fichier `.env.prod.local`

Sur le VPS, à la racine du dépôt cloné, hors dépôt (déjà ignoré par `.gitignore` et `.dockerignore` : `.env.*.local`) :

```bash
cd ~/TP-WEB2026-Symfony-With-Claude
umask 077
cat > .env.prod.local <<EOF
APP_SECRET=$(openssl rand -hex 32)
DB_NAME=app
DB_USER=app
DB_PASSWORD=$(openssl rand -hex 32)
DB_ROOT_PASSWORD=$(openssl rand -hex 32)
MAILER_DSN=smtp://mailer:1025
TRUSTED_HOSTS='^preprod\.example\.com\$'
DEFAULT_URI=https://preprod.example.com
SHOP_EMAIL=boutique@preprod.example.com
SERVER_NAME=preprod.example.com
EOF
chmod 600 .env.prod.local
```

Remplacer `preprod.example.com` par le vrai domaine (dans les quatre lignes) et `MAILER_DSN` selon le § 5. Dans ce heredoc, le `\$` de `TRUSTED_HOSTS` produit un `$` dans le fichier : vérifier avec `cat .env.prod.local` que la ligne est exactement `TRUSTED_HOSTS='^preprod\.example\.com$'`. Ne mettre **aucune quote** autour des valeurs `DB_*` (elles servent aussi telles quelles au § 7).

Contrôle sans rien démarrer : `dc config >/dev/null && echo OK` (fonction `dc` définie au § 6) ; une variable manquante est nommée dans le message d'erreur. Dans la sortie complète de `dc config`, `$$` est l'échappement de `$` : le conteneur reçoit bien un seul `$`.

Ne rien coller de ce fichier dans une conversation ni un ticket. Le conserver dans un coffre de mots de passe. Alternative possible plus tard : coffre Symfony (`secrets:set`), la clé `config/secrets/prod/prod.decrypt.private.php` restant hors dépôt.

Rotation : changer `APP_SECRET` invalide les sessions « se souvenir de moi » et les liens de vérification déjà envoyés (acceptable en préproduction) ; après modification de `.env.prod.local`, `dc up -d` recrée php et worker. `DB_PASSWORD` et `DB_ROOT_PASSWORD` ne s'appliquent qu'à l'initialisation du volume de base : les changer ensuite exige aussi un `ALTER USER` dans MariaDB.

## 4. Reverse proxy HTTPS (sur l'hôte)

Le reverse proxy termine TLS et transmet à `http://127.0.0.1:8000`. Il doit :

- **conserver l'en-tête `Host` d'origine** (sinon nginx coupe la connexion : serveur par défaut, 444) ;
- **ajouter** l'adresse du client à `X-Forwarded-For` ;
- **écraser** `X-Forwarded-Proto` (`https`) et `X-Forwarded-Host` (jamais les relayer tels que reçus du client) ;
- accepter des corps de requête d'au moins 3 Mo (téléversement d'images produit dans le back-office).

**Caddy** (le plus simple : certificat Let's Encrypt automatique ; il conserve `Host` et écrase les en-têtes `X-Forwarded-*` par défaut) — `/etc/caddy/Caddyfile` :

```
preprod.example.com {
    reverse_proxy 127.0.0.1:8000
}
```

**nginx de l'hôte** (certificat par `certbot --nginx` par exemple) :

```nginx
server {
    listen 443 ssl;
    server_name preprod.example.com;
    # ssl_certificate / ssl_certificate_key : posés par certbot
    client_max_body_size 3M;

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Host $host;
        proxy_set_header X-Forwarded-Port 443;
    }
}
server {
    listen 80;
    server_name preprod.example.com;
    return 301 https://$host$request_uri;
}
```

**Adresse source vue par la stack.** Un proxy de l'hôte qui se connecte à `127.0.0.1:8000` arrive dans le conteneur nginx par la passerelle du réseau Docker, `172.30.0.1` : c'est la valeur par défaut de `TRUSTED_PROXIES` et celle de `set_real_ip_from`. **Si le reverse proxy tourne lui-même dans un conteneur** (Traefik, Caddy en Docker…), il n'arrive pas par `172.30.0.1` : il faut alors adapter `TRUSTED_PROXIES` (fichier `.env.prod.local`) **et** `set_real_ip_from` (`docker/nginx/prod/real-ip.conf`, puis `dc build nginx && dc up -d`). Contrôle au § 8.

Si le sous-réseau `172.30.0.0/24` entre en conflit avec un réseau existant du VPS : modifier ensemble `compose.prod.yaml` (`subnet`), `TRUSTED_PROXIES` et `set_real_ip_from`.

## 5. E-mails : où les voir

Le site envoie des e-mails (lien de vérification d'adresse à l'inscription, confirmation de commande, commande expédiée / remboursée / annulée). Ils sont mis en file dans la base puis envoyés par le `worker`. **Un compte dont l'adresse n'est pas vérifiée peut se connecter mais pas commander** (ADR 0012) : sans moyen de lire les e-mails, un compte créé par le formulaire d'inscription ne pourra jamais commander.

Trois possibilités :

- **A. Relais SMTP réel** : `MAILER_DSN=smtp://utilisateur:motdepasse@smtp.example.net:587` (encoder en `%XX` les caractères spéciaux du mot de passe). Les e-mails partent vraiment : n'utiliser que des adresses de test que l'on contrôle (les comptes de démo en `@example.com` ne reçoivent rien).
- **B. Mailpit sur le VPS (recommandé pour une démonstration)** : tous les e-mails sont capturés, aucun ne sort. `MAILER_DSN=smtp://mailer:1025`, puis, **après** `dc up -d --wait database` (qui crée le réseau) et **avant** `dc up -d` (§ 6) :

  ```bash
  docker run -d --name ecommerce-preprod-mailpit --restart unless-stopped \
    --network ecommerce-preprod_default --network-alias mailer \
    -p 127.0.0.1:8025:8025 axllent/mailpit:v1.34.1
  ```

  Interface web consultée depuis le poste du formateur par un tunnel SSH : `ssh -L 8025:127.0.0.1:8025 utilisateur@vps`, puis `http://localhost:8025`. Le port 8025 n'est jamais ouvert publiquement. Ce conteneur ne fait pas partie du projet Compose : `dc down` ne l'arrête pas (`docker rm -f ecommerce-preprod-mailpit` pour le supprimer ; après un `dc down`, le recréer après le réseau).
- **C. Aucun e-mail** : `MAILER_DSN=null://null`. Les e-mails sont perdus ; pour débloquer un compte, marquer l'adresse vérifiée à la main :

  ```bash
  dc exec -T database sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' \
    <<< "UPDATE \`user\` SET email_verified_at = NOW() WHERE email = 'nouveau@example.com';"
  ```

Un e-mail qui n'a pas pu partir (SMTP injoignable…) est réessayé 3 fois, puis rangé dans le transport `failed` : `dc exec php php bin/console messenger:failed:show`, puis `messenger:failed:retry` une fois la cause corrigée (§ 11).

## 6. Premier déploiement

Toutes les commandes sont lancées sur le VPS par l'utilisateur de déploiement.

```bash
# 1. Code
git clone https://github.com/iren-savastre/TP-WEB2026-Symfony-With-Claude.git
cd TP-WEB2026-Symfony-With-Claude
git checkout main                 # ou l'étiquette / le commit de rendu

# 2. Variables : écrire .env.prod.local (§ 3.3), puis :
dc() { docker compose -f compose.prod.yaml --env-file .env.prod.local "$@"; }
dc config >/dev/null && echo "configuration OK"

# 3. Images (php cible prod, nginx cible nginx-prod) : quelques minutes
dc build

# 4. Base de données seule, attendre qu'elle soit « healthy »
dc up -d --wait database

# 5. Schéma : migrations AVANT de démarrer le worker (sinon il redémarre en boucle)
dc run --rm php php bin/console doctrine:migrations:migrate -n
dc run --rm php php bin/console doctrine:schema:validate     # attendu : deux [OK]

# 6. Facultatif : données et comptes de démo (§ 7)
# 7. Option B du § 5 : lancer Mailpit maintenant (docker run … ecommerce-preprod-mailpit)

# 8. Tout le reste : php, puis nginx et worker quand php est « healthy »
dc up -d --wait
dc ps                             # database, php, nginx « healthy » ; worker « Up »
```

`dc` est une fonction du shell courant : la redéfinir dans chaque nouvelle session SSH (ou l'ajouter à `~/.bashrc` avec un `cd` vers le dépôt). Ne pas lancer directement `dc up -d --build` sur une base vide : le worker démarrerait avant les migrations.

**Test de fumée** depuis le VPS (avant même le reverse proxy ; remplacer le domaine) :

```bash
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: preprod.example.com' -H 'X-Forwarded-Proto: https' http://127.0.0.1:8000/     # 302 (vers /fr, /en… selon la langue)
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: preprod.example.com' -H 'X-Forwarded-Proto: https' http://127.0.0.1:8000/fr   # 200
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: preprod.example.com' http://127.0.0.1:8000/_profiler                          # 404
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/                                                                  # 000 : Host inconnu, connexion coupée (444)
```

Un code 400 sur les deux premières lignes signale un `TRUSTED_HOSTS` qui ne correspond pas au domaine ; 000 sur les trois premières, un `SERVER_NAME` différent du `Host` envoyé.

## 7. Données et comptes de démo (facultatif)

Les fixtures (`doctrine:fixtures:load`, story Foundry `AppStory`) **ne peuvent pas être chargées depuis l'image de production** : `doctrine/doctrine-fixtures-bundle` et `zenstruck/foundry` sont des dépendances `--dev`, absentes de l'image (`composer install --no-dev`), et `src/DataFixtures`, `src/Factory`, `src/Story` sont exclus des services en `prod`. On les charge donc **une fois**, avec un conteneur jetable construit sur la cible `dev` du Dockerfile, branché sur le réseau et le volume d'images de la préproduction. Il travaille sur une copie du dépôt à l'intérieur du conteneur et ne laisse rien sur l'hôte.

**Attention : le chargement vide d'abord toutes les tables de l'application** (comptes, produits, commandes). À faire au premier déploiement, après les migrations (§ 6, étape 6), jamais sur une préproduction qui contient des données à garder.

```bash
# Image outil (cible dev : PHP + Composer + git), construite une fois
docker build -f docker/php/Dockerfile --target dev -t ecommerce-preprod-outils .

# Identifiants de la base (même fichier que la stack ; valeurs sans quotes)
set -a; . ./.env.prod.local; set +a

docker run --rm --user root --network ecommerce-preprod_default \
  -v "$PWD":/src:ro -v ecommerce-preprod_uploads_data:/uploads \
  -e APP_ENV=dev -e COMPOSER_ALLOW_SUPERUSER=1 \
  -e DATABASE_URL="mysql://$DB_USER:$DB_PASSWORD@database:3306/$DB_NAME?serverVersion=11.4.0-MariaDB&charset=utf8mb4" \
  ecommerce-preprod-outils sh -ec '
    mkdir /tmp/app
    tar -C /src --exclude=./vendor --exclude=./var --exclude=./public/uploads/products -cf - . | tar -C /tmp/app -xf -
    cd /tmp/app
    rm -rf public/uploads/products && ln -s /uploads public/uploads/products
    composer install --no-interaction --no-progress --no-scripts -q
    php bin/console doctrine:fixtures:load -n
    chown -R 33:33 /uploads'
```

Résultat attendu : `> purging database` puis `> loading App\DataFixtures\AppFixtures` ; 27 produits avec photo (copiées dans le volume `uploads_data`), 5 catégories, des commandes à différents statuts. Durée : environ une minute (téléchargement des dépendances). L'image outil peut ensuite être supprimée : `docker rmi ecommerce-preprod-outils`.

Comptes créés (mot de passe commun **`password`**, connu de tous puisqu'il figure dans le README) :

| E-mail | Rôle | Particularité |
|---|---|---|
| `admin@example.com` | `ROLE_ADMIN` (accès à `/admin`) | |
| `client@example.com` | `ROLE_USER` | adresse vérifiée, a déjà des commandes |
| `lea.dubois@example.com`, `marc.lefevre@example.com`, `sofia.janssens@example.com`, `ioana.popescu@example.com` | `ROLE_USER` | adresses vérifiées |
| `nouveau@example.com` | `ROLE_USER` | adresse **non vérifiée** : connexion possible, commande refusée tant que le lien n'est pas ouvert (§ 8) |

**Si la préproduction est joignable par d'autres personnes, changer au moins le mot de passe de l'administrateur** (aucune page ne le permet ; le hachage est fait par la console de l'image de production) :

```bash
HASH=$(dc run --rm -T php php bin/console security:hash-password 'UnVraiMotDePasse' 'App\Entity\User' -n | awk '/Password hash/ {print $3}')
echo "$HASH"                      # doit commencer par $2y$ ou $argon2
dc exec -T database sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' \
  <<< "UPDATE \`user\` SET password = '$HASH' WHERE email = 'admin@example.com';"
```

## 8. Vérifications finales

Depuis le VPS :

```bash
dc ps                                                       # rien en « Restarting »
dc logs --tail 50 worker                                    # pas d'erreur SQL en boucle
dc exec php php bin/console messenger:failed:show           # aucun message en échec
```

Depuis un navigateur (remplacer le domaine) :

1. `https://preprod.example.com/` redirige vers `/fr` (ou `/en`, `/nl`, `/ro` selon la langue du navigateur) ; page d'accueil, puis `/fr/catalogue` avec les photos des produits et les miniatures.
2. Connexion `/fr/connexion` avec `client@example.com` / `password` : ajouter un produit au panier (`/fr/panier`), valider la commande, payer avec « Simuler un succès » sur la page de paiement factice ; la commande apparaît dans « Mon compte » (`/fr/mon-compte/commandes`) ; l'e-mail de confirmation arrive (Mailpit, § 5).
3. Connexion avec `nouveau@example.com` : la validation d'une commande est refusée (adresse non vérifiée) ; dans « Mon compte », « Renvoyer l'e-mail de vérification » ; ouvrir le lien reçu **en restant connecté avec ce compte** : le lien doit pointer vers `https://preprod.example.com/...` (et nulle part ailleurs) ; la commande devient possible.
4. Inscription d'un nouveau compte (`/fr/inscription`) : l'e-mail de vérification arrive.
5. Connexion `admin@example.com` puis `/admin` : back-office (produits, catégories, commandes, utilisateurs) ; passer une commande payée à « expédiée » : l'e-mail « commande expédiée » arrive. `/admin/_ea_ui_kit` répond 404.
6. Changer de langue (en, nl, ro) depuis le sélecteur.

Contrôles techniques (outils de développement du navigateur, onglet Réseau, ou `curl -sI https://preprod.example.com/fr`) :

- cookie de session (`PHPSESSID`, après connexion) avec `Secure`, `HttpOnly` et `SameSite=Lax` — s'il manque `Secure`, `TRUSTED_PROXIES` ne correspond pas au reverse proxy ;
- en-tête `Strict-Transport-Security: max-age=300` présent ; pas de version dans `Server`, pas de `X-Powered-By` ;
- **IP source du reverse proxy** : après quelques pages, `dc logs --tail 5 nginx` doit montrer **l'IP publique du navigateur**, pas une adresse `172.x.x.x`. Si une adresse `172.x.x.x` (autre que celle attendue) apparaît, le proxy n'arrive pas par `172.30.0.1` : mettre cette adresse dans `TRUSTED_PROXIES` et `set_real_ip_from` (§ 4).

## 9. Mise à jour et retour arrière

**Mise à jour** vers un nouveau commit :

```bash
dc() { docker compose -f compose.prod.yaml --env-file .env.prod.local "$@"; }
# 1. Sauvegarde de la base (§ 10) AVANT toute migration
dc exec -T database sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --all-databases' | gzip > avant-maj-$(date +%F-%H%M).sql.gz
# 2. Garder les images actuelles pour un retour arrière rapide
docker tag ecommerce-preprod-php:latest ecommerce-preprod-php:precedent
docker tag ecommerce-preprod-nginx:latest ecommerce-preprod-nginx:precedent
git rev-parse HEAD > ../commit-precedent.txt
# 3. Nouveau code, nouvelles images
git fetch && git checkout <nouveau-commit>
dc build
# 4. Migrations avec la nouvelle image (l'ancienne version tourne encore)
dc run --rm php php bin/console doctrine:migrations:migrate -n
# 5. Recrée php, worker et nginx avec les nouvelles images
dc up -d --wait
```

`dc up -d` recrée le `worker` dès que son image a changé : il repart avec le nouveau code. **`messenger:stop-workers` lancé dans le conteneur `php` est sans effet sur le worker** (le signal passe par le cache sur disque de chaque conteneur, non partagé) : pour forcer une relance, `dc restart worker`. Ne pas recharger les fixtures lors d'une mise à jour (elles vident la base), **sauf exception ci-dessous**.

**Exception : passage à l'étape 22 (ADR 0013, contenu du catalogue traduit).** La migration `Version20261210145732` ajoute la colonne `translations` (vide) à `product` et `category`, sans copier de données. Sur une préproduction de démonstration (données de démo seulement), **recharger ensuite les fixtures** avec la procédure du § 7 pour obtenir les noms et descriptions traduits en anglais, néerlandais et roumain (puis rechanger le mot de passe de l'administrateur, § 7). Sans rechargement, rien ne casse : tout le contenu du catalogue s'affiche en français dans toutes les langues. Sur une base qui contient des données à garder, ne pas recharger : saisir les traductions dans le back-office (onglet « Traductions » des produits et catégories). Si la configuration LiipImagine (filtres de miniatures) a changé : `dc exec php php bin/console liip:imagine:cache:remove`.

**Retour arrière** :

- Sans migration en cause : remettre les images précédentes et le code correspondant :

  ```bash
  docker tag ecommerce-preprod-php:precedent ecommerce-preprod-php:latest
  docker tag ecommerce-preprod-nginx:precedent ecommerce-preprod-nginx:latest
  git checkout "$(cat ../commit-precedent.txt)"
  dc up -d --wait               # ne pas lancer dc build ici (inutile, les images sont reprises)
  ```

  (Sans images `:precedent` : `git checkout <commit-précédent> && dc build && dc up -d --wait`.)
- Avec une migration appliquée : les migrations ne sont pas annulées automatiquement. Restaurer la sauvegarde prise à l'étape 1 (§ 10) **avant** de redémarrer l'ancienne version : `dc stop php worker nginx`, restauration, puis les commandes ci-dessus.

Aucune commande destructrice sans réflexion : **`dc down -v` supprime les volumes (base, images produit, sessions)**. `dc down` seul (sans `-v`) arrête et supprime les conteneurs en gardant les données.

## 10. Sauvegardes

À mettre en place avant d'accueillir des données réelles (cron sur le VPS, copie hors serveur, chiffrée) :

- **Base** :

  ```bash
  dc exec -T database sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines --all-databases' | gzip > sauvegarde-$(date +%F).sql.gz
  ```

  Restauration (écrase les bases présentes dans la sauvegarde) :

  ```bash
  gunzip -c sauvegarde-AAAA-MM-JJ.sql.gz | dc exec -T database sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'
  ```

  Sauvegarde avant chaque migration ; restauration testée au moins une fois.
- **Images produit** : volume `ecommerce-preprod_uploads_data`, par exemple `docker run --rm -v ecommerce-preprod_uploads_data:/data:ro -v "$PWD":/backup alpine tar czf /backup/uploads-$(date +%F).tgz -C /data .`. Les miniatures (`media_cache_data`) se régénèrent : inutile de les sauvegarder.
- Conserver `.env.prod.local` dans un coffre de mots de passe, pas dans la sauvegarde en clair.

## 11. Journaux et surveillance

- Tout part sur stdout/stderr, collecté par Docker, pilote `json-file` avec **rotation** (10 Mo × 5 fichiers par service).
- **Audit des actions du back-office** (finding F6) : canal Monolog `admin`, JSON sur stderr du conteneur `php`. Consultation : `dc logs php | grep '"channel":"admin"'`. Les journaux Docker étant locaux et rotatifs (≈ 50 Mo par service), les exporter hors du VPS si une conservation plus longue est requise.
- Journaux d'accès nginx : `dc logs nginx` (les `/uploads/` et `/assets/` ne sont pas journalisés).
- Volume `logs_data` (`var/log`) : monté par précaution, normalement vide (Monolog écrit sur stderr).
- Le jeton CSRF des transitions de commande d'EasyAdmin passe dans la query string (`_token`) et apparaît donc dans les journaux d'accès nginx : jeton à durée limitée, accès aux journaux à restreindre.

```bash
dc ps                                                       # tous « healthy » / « Up »
dc exec php php bin/console messenger:failed:show           # messages en échec (e-mails non partis)
dc exec php php bin/console messenger:failed:retry          # après correction de la cause
dc logs --tail 100 worker
```

Un worker qui redémarre en boucle (`Restarting`) signale généralement une migration non appliquée ou une base injoignable.

## 12. Accès à la base

Pas de phpMyAdmin dans la stack. En cas de besoin ponctuel : `dc exec database sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'` (client en ligne de commande, utilisateur `DB_USER`), ou un tunnel SSH vers un client graphique local : `ssh -L 3307:<IP du conteneur database>:3306 utilisateur@vps` (adresse obtenue par `docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' ecommerce-preprod-database-1`). Ne jamais publier le port 3306 ni lancer phpMyAdmin sur le VPS.

## 13. Risque accepté : images remplacées ou supprimées (finding F5)

`vich_uploader` est configuré avec `delete_on_update: false` et `delete_on_remove: false` : l'image d'un produit remplacée ou supprimée reste sur le disque et **reste servie** par nginx (`/uploads/products/<fichier>`) à quiconque connaît l'URL. C'est **voulu et accepté** : l'historique des commandes (`OrderItem.productImage`, snapshot immuable) référence le nom de fichier au moment de l'achat. Conséquences : l'espace disque croît lentement ; une image retirée pour raison légale ne disparaît pas automatiquement. Procédure en cas de retrait forcé : supprimer le fichier dans le volume (`dc exec php rm public/uploads/products/<fichier>`), puis `dc exec php php bin/console liip:imagine:cache:remove` ; l'historique affichera alors une image manquante.

## 14. Points ouverts

- **CSP complète** (avec nonces) : le `Content-Security-Policy` actuel se limite à `frame-ancestors 'none'` à cause de l'importmap inline d'AssetMapper.
- **HSTS** volontairement à `max-age=300` : à relever (puis `includeSubDomains`) une fois le HTTPS stable. Pas de `preload`.
- Jeton CSRF des transitions admin dans la query string (§ 11).
- Pas de déploiement continu : la CI (`.github/workflows/ci.yml`) vérifie seulement ; le déploiement est manuel.
- Comptes de démo au mot de passe public (`password`) si les fixtures sont chargées (§ 7).
- Sauvegardes, supervision externe et exportation des journaux : procédures décrites, à automatiser sur un VPS durable.
- À confirmer sur le VPS réel : adresse source du reverse proxy vue par nginx (`172.30.0.1` attendu, contrôle au § 8).
