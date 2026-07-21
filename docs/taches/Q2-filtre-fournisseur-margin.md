# Q2 — Comportement du filtre fournisseur sur les marges

**Statut** : À arbitrer par Yann

## Contexte
`mmifp_margin_admin.php` gère des coefficients **par catégorie** (`llx_mmifp_margin_rule`,
clé `fk_categorie`). La page n'a donc **pas d'axe fournisseur natif**.

Le CDC marquait ce point « À valider ». J'ai implémenté la proposition par défaut sans que ce
soit arbitré : le filtre fournisseur restreint la liste aux **catégories contenant au moins un
produit du fournisseur sélectionné**.

## À confirmer
Est-ce le comportement attendu, ou faut-il autre chose (ex. des coefficients réellement
différenciés par fournisseur, ce qui changerait le modèle de données) ?

## Journal
- 2026-07-21 — question rouverte, comportement actuel documenté.
