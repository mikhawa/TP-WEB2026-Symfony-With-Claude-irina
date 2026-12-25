# Renommage du projet Docker et installation de la base locale

- **Date** : 2026-12-25 17:19
- **Branche** : main

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | diagnostic, renommage, migrations, fixtures, contrôles, rédaction de la fiche |

**Échecs et reprises** : première connexion à la base refusée (`Access denied`), volume MariaDB partagé avec un autre projet ; résolu par le renommage.

## Fichier(s) modifié(s)

- `compose.yaml` — modifié
- `docs/devops/docker-setup.md` — modifié
- `README.md` — modifié
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Projet Docker renommé `ecommerce-sandbox-irina` (image du worker : `ecommerce-sandbox-irina-php`).
- Pile relancée sur un volume neuf `ecommerce-sandbox-irina_database_data` ; ancien volume `ecommerce-sandbox_database_data` conservé intact.
- Lien de connexion du README corrigé (`/fr/connexion`, l’ancien répondait 404).
- 4 migrations appliquées, fixtures chargées : 27 produits, 5 catégories, 7 utilisateurs, 8 commandes.

## Raison

Plusieurs dossiers du poste déclaraient `name: ecommerce-sandbox` et partageaient le même volume de base, avec des mots de passe différents.

## Vérification

`verificateur` non lancé (aucun code applicatif modifié), PHPUnit non lancé. Contrôles de la session principale : `lint:container` OK, `doctrine:schema:validate` OK, pages du front, phpMyAdmin et Mailpit en 200, image de produit servie, worker démarré.

## Mémoire

`.claude/MEMORY.md` mis à jour (Point de reprise).

## Message de commit proposé

```
chore: nom de projet Docker propre au dépôt (ecommerce-sandbox-irina)
```
