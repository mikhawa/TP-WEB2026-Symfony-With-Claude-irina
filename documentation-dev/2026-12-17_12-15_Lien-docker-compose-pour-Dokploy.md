# Lien `docker-compose.yml` pour le déploiement Dokploy

- **Date** : 2026-12-17 12:15
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Opus 5.5) | diagnostic du journal Dokploy, création du lien, contrôles `compose config`, doc, fiche |

**Échecs et reprises** : deux déploiements Dokploy en échec (« Compose file not found ») : la commande lancée reste `-f ./docker-compose.yml` malgré le *Compose Path* `./compose.dokploy.yaml` saisi dans l'interface ; contournement choisi par l'utilisateur.

## Fichier(s) modifié(s)

- `docker-compose.yml` — créé (lien symbolique vers `compose.dokploy.yaml`)
- `docs/devops/dokploy-preprod.md` — modifié
- `documentation-dev/2026-12-17_12-15_Lien-docker-compose-pour-Dokploy.md` — créé

## Résumé des changements

- Lien symbolique `docker-compose.yml` → `compose.dokploy.yaml` : Dokploy trouve son fichier par défaut, la stack reste définie dans un seul fichier.
- Git enregistre bien le lien en mode `120000` malgré `core.symlinks=false` (essai dans un dépôt jetable) ; à commiter depuis WSL, pas depuis Git Bash Windows.
- Doc § 4 : contournement expliqué sous *Compose Path*.

## Raison

Dokploy ignore le champ *Compose Path* sur ce serveur ; l'utilisateur a choisi le contournement plutôt qu'une investigation de l'interface.

## Vérification

Sans objet pour `verificateur` (aucun code PHP, Twig ni YAML de `config/` modifié). Contrôles faits : `docker compose config -q` en dev OK (utilise `compose.yaml`, avertissement « Found multiple config files ») ; `docker compose -f ./docker-compose.yml config -q` avec un env factice OK (alias `souffle-irina-php`, `PHP_UPSTREAM`).

## Mémoire

Inchangé.

## Message de commit proposé

```
fix: lien docker-compose.yml vers compose.dokploy.yaml pour Dokploy
```
