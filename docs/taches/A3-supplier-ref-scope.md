# A3 — `SUPPLIER_REF` rapproche sans filtre fournisseur

**Statut** : **Fait** — 2026-07-21 · commit `f905d1c` · **Priorité** : P0

## Ce qui est cassé
`class/mmifp_matcher.class.php:94-99` — le JOIN sur `product_extrafields.supplier_ref` n'a
aucune condition sur le fournisseur.

## Cas réel (dev)
Produit `PI-00160` « Pompe à chaleur piscine MS DERCYA R32 » porte une ligne tarif CF GROUP à
**10,14 €** — le prix d'un « Mastic colle MS9000 tube 125 ml ». Collision sur la référence
`MS125` (référence interne DERCYA vs référence colle CF GROUP).
Journal rowid 491 · ligne tarif `llx_product_fournisseur_price` rowid 5798.

## Cadrage (2026-07-21) — mesuré en base

**Ce n'est pas un cas limite, c'est 100 % de la production de la stratégie.** Les stratégies
s'enchaînent sur les lignes encore PENDING ; la stratégie 2 couvre déjà le couple
`(fk_soc, ref_fourn)` dans `product_fournisseur_price`. La 3 ne s'exécute donc que sur ce que
la 2 n'a pas pris — c'est-à-dire, par construction, des produits qui **n'ont pas** ce
fournisseur. Vérifié : sur 254 rapprochements `SUPPLIER_REF`, **0** portait sur un produit
ayant déjà le fournisseur du lot.

**La paire fournisseur+réf existe pourtant au niveau produit** (point soulevé par Yann, que le
premier cadrage avait manqué) :

| Extrafield | Libellé | Renseigné |
|---|---|---|
| `fk_soc_fournisseur` | Fournisseur par défaut | 2 141 / 2 177 |
| `supplier_ref` | Réf. Fourn. | 2 102 / 2 177 |
| **paire complète** | | **2 102** (100 % de ceux qui ont une réf) |

La stratégie ignorait simplement le champ compagnon disponible juste à côté. Ajouter
`AND pe.fk_soc_fournisseur = s.fk_soc` rejetterait **les 254**, dont `MS125`.

**La spec était plus stricte que le code.** `spec.md` §10.4 point 3 prescrivait cette stratégie
« pour les produits qui ont déjà un `supplier_ref` rempli **mais pas encore de ligne dans
`product_fournisseur_price`** ». Cette condition n'a jamais été codée. Population visée par la
spec aujourd'hui : **3 produits**.

**Les 253 lignes FLUIDRA sont probablement justes sur le fond** : lot FCF, produits rattachés à
FIF, deux entités du même groupe partageant la numérotation d'articles ; les réfs correspondent
au caractère près. La divergence de libellés (203/254) mesure le vocabulaire (libellé court
fournisseur vs libellé catalogue), pas la justesse. La vraie question est métier : *quand FCF
tarife un article sourcé FIF, est-ce un changement de source à acter ?*

**Effet de bord repéré (latent, non réalisé)** : la paire est un **cache dénormalisé** maintenu
par un trigger de `mmiproduct` (module **partagé** — lecture seule pour nous) sur
`SUPPLIER_PRODUCT_BUYPRICE_CREATE/MODIFY/DELETE`. Ce trigger **écrase le fournisseur par défaut
du produit** à chaque écriture de prix d'achat (il porte lui-même un
`@todo do not replace actual default !`). Nos projections appellent `add_fournisseur` /
`update_buyprice` : si la constante `MMI_PRODUCT_PRODUCT_DEFAULT_SUPPLIER_UPDATE` passait à 1,
**l'outil réécrirait silencieusement le fournisseur par défaut des produits qu'il touche**.
Vérifié au 2026-07-21 : constante absente → trigger inactif → aucun dégât (produit 567 toujours
sur DERCYA, `tms` de 2022, aucun produit modifié depuis le 09/06).
→ **À vérifier avant toute mise en production** (reporté dans [G1](G1-mise-en-production.md)).

## Options

| Option | Effet | Coût |
|---|---|---|
| **A. Scoper sur `fk_soc_fournisseur`** | La stratégie devient un vrai « fournisseur+réf ». Rejette les 254. Conserve l'intention de la spec (produits dont la paire existe sans ligne tarif chez ce fournisseur : ~184) | **1 ligne** |
| **B. Quarantaine** | Un rapprochement non scopé ne crée **jamais** de ligne tarif : il propose | Petit |
| **C. Passer par `product_fournisseur_price`** (proposition Yann) | Source canonique, porte le fournisseur → on peut dire *à qui* appartient la réf. Mais la stratégie 2 fait déjà ça à fournisseur égal ; sans filtre on retrouve exactement les 254 | Moyen |

Mesures : les 254 réfs sont **toutes** retrouvables dans `product_fournisseur_price` (254/254),
chacune pointant vers **1 seul** produit. Perte de rappel d'une approche pfp pure sur les
données actuelles : **0**.

**Coût commun à A et B** : les 253 FLUIDRA repassent en non rapprochées. Le lot 1 tombe de 634
à 381 lignes rapprochées → arbitrage humain.

## À faire aussi
Nettoyer la ligne tarif erronée en dev (pfp 5798) une fois le correctif en place.

## Critère de fin
Aucun rapprochement ne crée de ligne tarif chez un fournisseur qui n'est pas celui du lot, sans
validation humaine explicite.

## Journal
- 2026-07-21 — identifié par l'audit, mécanisme et cas réel confirmés en base.
- 2026-07-21 — cadrage à la demande de Yann. **Correction d'une erreur d'analyse de ma part** :
  j'avais affirmé que l'extrafield ne pouvait pas porter de dimension fournisseur ; c'est faux,
  `fk_soc_fournisseur` existe et est renseigné à 100 % sur les produits concernés. Yann avait
  raison : la clé fournisseur+réf était disponible, la stratégie l'ignorait.
- **En attente** : décision métier FCF/FIF (création auto ou arbitrage) avant modification.
- 2026-07-21 — **décision Yann** : « pas très chaud pour cette méthode de rapprochement, ou en
  tout cas la mettre en option avec de gros warnings » (en parlant du `supplier_ref` **sans**
  `supplier_id`). Option A + B retenues, implémentées en `f905d1c` :
  - la stratégie exige désormais **les deux** extrafields (`fk_soc_fournisseur` + `supplier_ref`) ;
  - le comportement précédent devient l'option `MMIFP_MATCH_SUPPLIER_REF_CROSS_SOC`,
    **désactivée par défaut**, avec avertissement explicite sur la page de configuration ;
  - même activée elle ne peut plus nuire : lignes marquées `SUPPLIER_REF_XSOC`, signalées avec
    motif, et **interdiction de créer une ligne tarif** chez un fournisseur qui n'a pas le
    produit (la mise à jour d'une ligne existante reste permise).
  Vérifié en dev : par défaut le lot FLUIDRA passe de 634 à 381 rapprochements, tous sur des
  produits réellement sourcés chez ce fournisseur ; option activée, 21 lignes XSOC parvenues au
  projecteur → **21 refusées, 0 ligne tarif créée**.
  → La question métier FCF/FIF devient un choix explicite d'exploitation, plus un effet de bord.
- **Reste** : nettoyer la ligne tarif erronée en dev (pfp 5798, pompe à chaleur à 10,14 €).
