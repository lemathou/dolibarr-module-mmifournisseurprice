# A3 — `SUPPLIER_REF` rapproche sans filtre fournisseur

**Statut** : À faire · **Priorité** : P0 · **Effet** : prix faux sur le mauvais produit

## Ce qui est cassé
`class/mmifp_matcher.class.php:94-99` — le JOIN sur `product_extrafields.supplier_ref` n'a
aucune condition sur `fk_soc`.

## Cas réel (dev)
Produit `PI-00160` « Pompe à chaleur piscine MS DERCYA R32 » porte une ligne tarif CF GROUP à
**10,14 €** — le prix d'un « Mastic colle MS9000 tube 125 ml ». Collision sur la référence
`MS125` (référence interne DERCYA vs référence colle CF GROUP).
Journal rowid 491 · ligne tarif `llx_product_fournisseur_price` rowid 5798.

253 autres lignes (lot FLUIDRA COMMERCIAL FRANCE) sont rapprochées sur des produits dont le
seul fournisseur est FLUIDRA INDUSTRY. Toutes en `needs_review=1`, non projetées.

## Cible
Scoper la stratégie au fournisseur du lot, ou la déclasser en simple suggestion `needs_review`
sans création de ligne tarif.

## À faire aussi
Nettoyer la ligne tarif erronée en dev (pfp 5798) une fois le correctif en place.

## Critère de fin
Aucune ligne rapprochée sur un produit qui n'a pas déjà ce fournisseur, ou alors uniquement
en suggestion à valider.

## Journal
- 2026-07-21 — identifié par l'audit, mécanisme et cas réel confirmés en base.
