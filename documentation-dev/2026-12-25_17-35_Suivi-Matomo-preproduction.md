# Suivi Matomo sur toutes les pages en préproduction

- **Date** : 2026-12-25 17:35
- **Branche** : main

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus | implémentation, tests, analyse des échecs, rédaction de la fiche |
| verificateur | haiku | linters OK ; suite complète en 4 parts parallèles : 944 tests, 4 échecs (part 4) |

**Échecs et reprises** : 4 échecs de `PageCreditsPhotosTest::testChaqueEntreeCiteSourceAuteurEtLicence` (fr, en, nl, ro), reproduits en relançant la part seule. Cause trouvée par la session principale : ce test n'utilise pas `ResetDatabase` et dépend des données laissées par les tests précédents ; le découpage changeait l'ordre. Sans lien avec Matomo. `tests/Functional` relancé en entier dans l'ordre normal : 387 tests OK.

## Fichier(s) modifié(s)

- `templates/_partials/_matomo.html.twig` — créé
- `templates/base.html.twig` — modifié
- `templates/bundles/EasyAdminBundle/layout.html.twig` — créé
- `templates/bundles/TwigBundle/Exception/error.html.twig` — modifié
- `config/packages/twig.yaml` — modifié
- `config/services.yaml` — modifié
- `compose.dokploy.yaml` — modifié
- `docs/devops/dokploy-preprod.md` — modifié
- `tests/Functional/Suivi/SuiviMatomoTest.php` — créé
- `.claude/MEMORY.md` — modifié

## Résumé des changements

- Code Matomo (`matomo.cf2m.tech`, site 5) dans le `<head>` du front, des pages d'erreur 403, 404 et 500, et du back-office.
- Activé par `MATOMO_SITE_ID` (`"5"` dans `compose.dokploy.yaml`) ; vide par défaut, donc aucun suivi en dev, en test ni avec `compose.prod.yaml`.
- Navigation Turbo : page vue supplémentaire sur `turbo:load` quand l'URL change (sinon seule la première page serait comptée).
- Non couvert : page d'erreur de secours d'EasyAdmin (`exception_standalone.html.twig`), gabarit autonome sans bloc à surcharger.
- Dans le back-office, Matomo reçoit les URL et les titres des pages consultées.

## Raison

Demande de l'utilisateur : mesurer l'audience de la préproduction, administration comprise.

## Vérification

- `lint:container`, `lint:twig`, `lint:yaml` : OK ; PHPStan : aucune erreur.
- PHPUnit : `tests/Unit` et `tests/Integration` OK (parts 1 et 2) ; `tests/Functional` OK dans l'ordre normal (387 tests, dont les 7 du suivi). Verdict de `verificateur` : ÉCHEC sur l'exécution découpée, expliqué ci-dessus.
- Comptage Turbo vérifié par une simulation du script sous Node, pas dans un navigateur ; réception des visites dans Matomo à contrôler après déploiement.

## Mémoire

`.claude/MEMORY.md` mis à jour (Point de reprise, Points ouverts).

## Message de commit proposé

Code déjà commité par l'utilisateur (`3bbb765`). Pour la fiche et la mémoire :

```
docs: fiche et mémoire du suivi Matomo
```
