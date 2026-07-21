# T9 — Refactor : fonction unique « traiter le lot »

**Statut** : À faire · **Priorité** : après P0/P1/P2

## Constat racine
La chaîne compte 4 étapes — **ingest → match → pricing → project** — et **chaque porte
d'entrée en réimplémente un sous-ensemble** :

| Porte | ingest | match | pricing | project | compteurs d'en-tête |
|---|---|---|---|---|---|
| CLI (4 scripts) | ✅ | ✅ | ✅ | ✅ | ✅ |
| Page d'upload | ✅ | ✅ | ❌ (D5) | ✖ (par choix) | partiel |
| Journal « projeter » | — | — | — | ✅ | ❌ (D1) |
| Fiche unitaire | — | manuel | — | ✅ sans policy (A2) | ❌ (D2) |
| Cron | — | — | — | ✅ | partiel (C3) |

C'est l'origine de F1 (corrigé), A2, C3, D1, D2 et D5. Corriger les constats un par un laisse
le problème intact : la prochaine porte d'entrée reproduira l'oubli.

## Second constat racine
**Les garde-fous sont optionnels par construction** : `$policy` acceptée à `null`, pas de
branche `else` sur `apply_mode` (fail-open sur `INCREMENT`, pourtant autorisé par le schéma),
`num()` qui dégrade au lieu d'échouer, `INSERT IGNORE` qui masque les rejets.
→ Le comportement par défaut doit devenir le plus restrictif.

## Cible
Une fonction unique « traiter le lot », paramétrée par les étapes voulues, que toutes les
portes appellent. Le report des compteurs d'en-tête et le chargement de la policy y vivent,
pas chez l'appelant.

## Journal
- 2026-07-21 — cause racine dégagée par l'audit.
