# F2 — Tests unitaires des fonctions pures

**Statut** : **Fait** — 2026-07-21 · commit `7adc678`

## Contexte
Le module n'avait aucun test de logique métier. Il restait deux fichiers :
- `test/phpunit/MMIFournisseurPriceFunctionalTest.php` — squelette modulebuilder étendant
  `PHPUnit_Extensions_Selenium2TestCase` (API PHPUnit 4/5, morte). Ne teste que « le module
  s'active ». **Inutilisable.**
- `scripts/mmifp_parser_selftest.php` — comparateur parser dédié ↔ parser générique. Réel et
  utile, mais d'un seul usage.

## Choix : lanceur maison, sans dépendance
`phpunit` n'est pas installé et il n'y a pas de `vendor/` à la racine. Ajouter composer dans un
module custom Dolibarr aurait introduit une dépendance de déploiement que rien d'autre dans ce
dépôt n'a. Le dépôt possédait déjà le pattern « script de selftest » : on le suit.

Rendu possible par un fait vérifié : les classes concernées se chargent en **PHP nu**, sans
Dolibarr, sans base. Tout ce qui exige `$db` / `$user` / `$conf` n'a donc pas sa place ici.

    php scripts/mmifp_selftest.php          tout
    php scripts/mmifp_selftest.php num      un groupe

Code de sortie 1 si un test échoue (utilisable en pré-commit / intégration).

## Couverture (38 assertions)
- **`num()`** — la fonction du bug A4 : vide vs illisible, virgule/point, insécables (dont
  U+202F d'Excel FR), symboles monétaires, `%` littéral, format anglo-saxon, négatifs entre
  parenthèses, zéro.
- **`fingerprint()`** — deux grilles d'une même année doivent différer (régression du cast en
  `int` qui écrasait la date), sensibilité au prix et à la hausse.
- **`buildLabel()`** — le préfixe est le vrai fournisseur (régression du littéral « FLUIDRA »),
  repli sur le millésime sans date, remise par famille, mention de hausse.
- **`normalizeEan()`**.

## Le test a des dents — vérifié
Réintroduction volontaire du bug A4 (`num()` rendant `null` sur illisible) → **5 assertions
passent au rouge**, exactement les cas du bug. Restauration → 38 au vert.

## Suite possible
Le gros morceau non couvert est la **décision d'application** (A1/A2 : appliquer / sauter /
périmé / protégé), aujourd'hui noyée dans une méthode de 200 lignes entrelacée d'appels SQL.
L'extraire en fonction pure `decide(...)` la rendrait testable comme une table de vérité — et
le bug A1 aurait été rouge dès la première exécution. À faire avec [T9](T9-chaine-unique.md).

## Journal
- 2026-07-21 — créé avec A4, sur validation de Yann (« ok enchaine »).
