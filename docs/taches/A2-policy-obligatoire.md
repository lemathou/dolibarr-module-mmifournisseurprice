# A2 — `$policy` optionnel : la fiche de revue court-circuite les garde-fous

**Statut** : **Fait** — 2026-07-21 · commit `1577c60` · **Priorité** : P0 · **Effet** : retouche manuelle écrasée

## Ce qui est cassé
`mmifp_staging_card.php:143` appelle `applyPriceToProduct()` sans le 9ᵉ argument `$policy`,
or tout le bloc de garde de `class/mmifp_projector.class.php:104` est conditionné à
`is_array($policy)`.

Conséquences sur ce chemin : garde-fou retouche manuelle inactif, `apply_mode` (`FILL`)
ignoré, provenance journalisée falsifiée au 1ᵉʳ janvier.

## Scénario
La projection en masse protège une retouche manuelle et flague la ligne « retouche manuelle
protégée » → l'opérateur ouvre cette ligne signalée pour l'arbitrer et clique « Projeter » →
la retouche est écrasée sans avertissement. **L'écran d'arbitrage annule la protection qu'il
affiche.**

## Cible
Rendre `$policy` obligatoire, chargée depuis le lot. Traiter aussi le retour `'protected'`
dans `mmifp_staging_card.php:150-155`, qui annonce aujourd'hui « Tarif projeté » pour tout
statut autre que `'skipped'`.

## Critère de fin
Depuis la fiche unitaire : une ligne dont le prix vif a été retouché hors outil n'est pas
écrasée, et le message le dit.

## Journal
- 2026-07-21 — identifié par l'audit, confirmé par lecture du code.
- 2026-07-21 — **corrigé** (`1577c60`). `MMIFP_Projector::batchPolicy()` charge la politique
  depuis le lot quand l'appelant ne la fournit pas ; elle ne vaut jamais `null`. Un
  `apply_mode` inconnu (ex. `INCREMENT`, autorisé par le schéma) retombe sur `REPLACE_STALE`
  au lieu de traverser sans garde-fou — le défaut n'est plus le comportement le plus
  destructeur. `mmifp_staging_card.php` distingue désormais les messages `stale` et
  `protected`, au lieu d'annoncer « Tarif projeté » pour tout statut autre que `skipped`.
