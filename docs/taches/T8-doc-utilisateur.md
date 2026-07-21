# T8 — Documentation utilisateur & aide interactive

**Statut** : À cadrer · Demandé par Yann le 2026-07-21

## Objectif
Que l'outil soit utilisable sans accompagnement.

## Pistes à arbitrer avec Yann
- **Aide contextuelle in-app** : bulles Dolibarr (`$form->textwithpicto`) sur les notions
  métier non évidentes — date d'application vs millésime, REPLACE_STALE, « retouche manuelle
  protégée », familles de remise, statuts de couverture (À jour / Obsolète / À projeter /
  Non rapproché / À arbitrer).
- **Guide de la page d'import** : rappeler la chaîne (aperçu → validation → rapprochement →
  projection) et ce que chaque étape écrit ou n'écrit pas.
- **Mode opératoire par fournisseur** : où trouver le fichier, quel archétype de grille
  (net direct / catalogue×remise / hausse seule / PDF-only), quels pièges connus.
- **Support** : page d'aide dans le module, documentation Nextcloud liée depuis l'UI, ou les deux.

## Dépendance
À rédiger **après** T7 : documenter maintenant la projection et les garde-fous reviendrait à
décrire un comportement qui va changer.

**Sans risque en parallèle** : l'aide sur les notions métier stables (familles de remise,
archétypes de grilles, statuts de couverture).

## Journal
- 2026-07-21 — demande de Yann, ticket ouvert.
