# F1 — En-tête de lot incohérent après import UI

**Statut** : **Fait** — 2026-07-21 · commit `2e0ac42`

## Ce qui était cassé
`MMIFP_Matcher::matchBatch()` rapprochait les lignes de staging mais ne reportait pas les
compteurs sur `llx_mmifp_crawl_batch` : ce report était dupliqué dans
`scripts/mmifp_match.php` **seulement**. Le chemin CLI enchaîne les deux scripts, la page
d'upload appelle `matchBatch()` directement → le lot restait à `status=PARSED` avec
`nb_items_matched/ambiguous/unmatched` à zéro alors que le staging était correctement
rapproché. L'accueil et le journal affichaient donc des chiffres faux pour tout lot importé
depuis l'UI.

## Correctif
Report remonté **dans** `matchBatch()` (`updateBatchCounters`) pour que tout chemin d'appel
laisse le lot cohérent ; le script CLI ne duplique plus l'UPDATE.

## Vérification
Import PDF FILTRINOV via l'UI, comparé au lot CLI de référence (#14) :
lot identique — 108 lignes parsées / 105 en staging `UNMATCHED` / `status=MATCHED`.
Base restaurée à l'identique après test (capture/restore).

## Trace
Ce bug a déclenché l'audit du 2026-07-21, qui a trouvé la même famille de défaut ailleurs
(D1, D2) et la cause racine (T9).
