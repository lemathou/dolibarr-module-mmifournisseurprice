# A5 — Clé de provenance incohérente entre lecture et écriture

**Statut** : À faire · **Priorité** : P0 · **Effet** : garde-fou faux positif ET faux négatif

## Ce qui est cassé
`class/mmifp_projector.class.php:199-216` lit la provenance sur `(fk_product, fk_soc)`, alors
que `:79-81` écrit sur `(fk_product, fk_soc, ref_fourn)`. Quand un produit a plusieurs lignes
tarif chez le même fournisseur, le garde-fou compare **deux lignes différentes**.

Même famille : `class/mmifp_matcher.class.php:103-107` affecte `fk_product_fournisseur_price`
sans jointure sur `ref_fourn` ni contrôle d'unicité → rattachement arbitraire (MySQL choisit).

## Cas réels (5 groupes en base)
```
fk_product=50  fk_soc=4  VRESR04F@357.52  vs  VRESRO4F@387.52   (typo O/zéro, 30 € d'écart)
fk_product=1099 fk_soc=2  075326@8.13     vs  07326@8.45
fk_product=1100 fk_soc=2  075336@8.46     vs  075327@8.80
```

## Scénario
Faux positif : une grille légitime arrive sur `VRESR04F` ; la dernière ligne de journal du
couple concerne `VRESRO4F` → écart de 30 € → « retouche manuelle protégée » **mensongère**,
la grille n'est jamais appliquée et chaque relance reproduit le verdict.
Faux négatif symétrique : une vraie retouche est écrasée sans bruit.

## Cible
Aligner lecture et écriture sur `fk_product_fournisseur_price`.

## Critère de fin
Sur un produit à deux lignes tarif chez le même fournisseur, chaque ligne est protégée et
mise à jour indépendamment.

## Journal
- 2026-07-21 — identifié par l'audit, 5 groupes confirmés en base.
