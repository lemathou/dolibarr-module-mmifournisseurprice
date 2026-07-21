# C1 — Aucune migration de schéma

**Statut** : À faire · **Priorité** : P2 · **BLOQUANT PROD**

## Ce qui est cassé
Les colonnes ajoutées par T6 — `batch.auto_apply`, `batch.auto_applied_at`,
`price_application.effective_date` — n'existent que dans les fichiers `CREATE TABLE`.
Aucun fichier de migration dans `sql/`.

À la réactivation du module, Dolibarr rejoue les `.sql` mais **tolère l'erreur « table déjà
existante »** (`admin.lib.php:478`) → sur une installation existante, le `CREATE TABLE` est
sauté et les colonnes ne sont **jamais** ajoutées. La prod planterait sur
`Unknown column 'effective_date'`.

En dev, les colonnes existent parce qu'elles ont été ajoutées à la main pendant le
développement — d'où l'illusion que tout allait bien.

## Cible
Fichier de migration avec des `ALTER TABLE … ADD COLUMN`, idempotent puisque
`DB_ERROR_COLUMN_ALREADY_EXISTS` fait partie des erreurs tolérées par `run_sql`.

## Critère de fin
Sur une base où les tables existent **sans** les colonnes T6, réactiver le module les ajoute.
À vérifier sur une copie de la base avant la prod.

## Journal
- 2026-07-21 — identifié en propre, comportement de `run_sql` confirmé par lecture du cœur.
