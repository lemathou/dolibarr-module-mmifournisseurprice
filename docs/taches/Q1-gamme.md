# Q1 — La « gamme » : 3ᵉ axe de rubrique

**Statut** : À arbitrer par Yann

## Contexte
Le CDC définit la rubrique comme **3 axes cumulables** : catégorie produit Dolibarr + famille
tarifaire fournisseur + **gamme**. Seuls les deux premiers sont implémentés (T4).

## Ce qu'on sait maintenant
J'avais dit « pas de source fiable en base » — c'était trop pessimiste. La source existe :
`llx_mmifp_supplier_famille.gamme_code` / `gamme_label`, joignable depuis
`staging.discount_category`. Le problème est la **couverture** :

| Fournisseur | Lignes staging | Rattachées à une gamme |
|---|---|---|
| FLUIDRA | 5 508 | **5 508** (100 %) |
| C.C.E.I | 310 | **310** (100 %) |
| APF | 16 827 | 0 |
| CF GROUP, POOLSTAR, HYDRALIANS, ACWA, JM COVER, FILTRINOV | ~1 800 | 0 |

## Options
1. Implémenter en l'assumant partiel (filtre utile pour FLUIDRA/CCEI, vide ailleurs).
2. Peupler `supplier_famille` pour les autres fournisseurs d'abord.
3. Abandonner l'axe.

## Journal
- 2026-07-21 — couverture mesurée en base, options posées.
