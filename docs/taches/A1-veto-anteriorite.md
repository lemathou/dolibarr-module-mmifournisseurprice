# A1 — REPLACE_STALE ne bloque pas une grille ancienne

**Statut** : À faire · **Priorité** : P0 · **Effet** : prix d'achat faux en base

## Ce qui est cassé
`class/mmifp_projector.class.php:113-119`. Le saut n'a lieu que si la grille en base est plus
récente **ET** que le prix correspond déjà. Dès que le prix diffère — le cas où l'écrasement
est destructeur — la condition tombe et on écrit. L'antériorité n'est jamais un veto,
seulement un raccourci quand il n'y a rien à faire.

## Scénario
Grille de juin projetée. Un opérateur reprojette le lot de janvier depuis le journal →
le tarif de juin est remplacé par celui de janvier, tracé comme une application normale.
Le garde-fou retouche manuelle ne rattrape rien (le prix vif vient bien de l'outil).

Aggravé par A2 : la fiche unitaire journalise une provenance au 1ᵉʳ janvier, ce qui fait
passer des produits à jour pour périmés → l'écrasement devient systématique.

## Cible
Séparer les deux notions :
- `prov.date > incomingDate` → **veto inconditionnel** (grille entrante périmée)
- dates égales → sauter si le prix correspond
- `prov.date < incomingDate` → appliquer

## Critère de fin
Test rejouable : projeter une grille récente, puis tenter une grille plus ancienne avec un
prix différent → **refus**, prix inchangé, motif tracé. Ce cas n'avait jamais été testé.

## Journal
- 2026-07-21 — identifié par l'audit, confirmé par lecture du code.
