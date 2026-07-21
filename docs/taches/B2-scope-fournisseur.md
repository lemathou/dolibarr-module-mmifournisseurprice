# B2 — UPDATE/DELETE sur `rowid` client sans scope fournisseur

**Statut** : À faire · **Priorité** : P1

## Ce qui est cassé
`mmifp_hike_admin.php:77,92` et `mmifp_famille_admin.php:84` exécutent `DELETE`/`UPDATE` sur
un `rowid` venu intégralement du client, sans `AND fk_soc = …` ni `AND entity = …`.
Le `rowid` n'est pas contraint à la liste affichée.

## Scénario
Un utilisateur de la page « Hausses » du fournisseur A poste un `rowid` appartenant au
fournisseur B → suppression d'une règle que l'UI ne lui montrait pas. Combiné à B1,
déclenchable à distance.

## Portée
Limitée aujourd'hui : le droit `ingest→write` est global au module, l'utilisateur pouvait de
toute façon changer de fournisseur dans l'UI. Le vrai enjeu est la traçabilité et le
franchissement d'entité (cf. B3).

## Critère de fin
Toute écriture est contrainte au périmètre affiché (`fk_soc` + `entity`).

## Journal
- 2026-07-21 — identifié par l'audit.
