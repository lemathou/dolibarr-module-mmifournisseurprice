# A6 — Doublon de référence : écrasement silencieux

**Statut** : À faire · **Priorité** : P0 · **Effet** : perte d'un tarif

## Ce qui est cassé
`class/mmifp_ingestor.class.php:221-231` — `ON DUPLICATE KEY UPDATE` sur la clé
`(fk_soc, valid_year, ref_fourn)`, sans le moindre avertissement.

## Cas réels (14 doublons en base)
- **POOLSTAR** `SP-HLKITBYPASS` : deux produits distincts (Poolex à 83,08 € et Spa Holl's à
  79 €) → le second écrase le premier.
- **FILTRINOV** : 6 doublons parce que la colonne gauche du PDF est un **libellé court**, pas
  une référence unique (`TELECOMMANDE` couvre deux produits). Un matching `REF_FOURN` sur
  cette clé est faux par construction.
- **CCEI** : même référence sur deux onglets avec des prix catalogue différents
  (`PF10R25A` : 21,00 € et 20,40 €), sans arbitrage.

## Cible
Détecter les doublons à l'ingestion et les remonter **dans l'aperçu**, avant écriture.
Décider avec Yann de la règle d'arbitrage (premier gagnant / dernier gagnant / refus).

## Critère de fin
Un fichier contenant deux fois la même référence le signale dans l'aperçu.

## Journal
- 2026-07-21 — identifié par l'audit, 14 doublons confirmés en base.
