# M1 — Méthode : comment travailler les étapes d'un CDC

**Statut** : À affiner · **Portée** : **transverse**, pas propre à `mmifournisseurprice`
**Ouvert** : 2026-07-21, à la demande de Yann — « on va affiner cela »

> ⚠️ **Emplacement provisoire.** Yann a demandé ce ticket « sur le projet PM ». Je n'ai pas
> trouvé ce projet : absent de Notion (workspace quasi vide), les projets Dolibarr sont des
> affaires clients, et les dépôts connus (gogs.iprospective.fr, gitlab `sfy/pisceen-dercya`)
> ne sont pas énumérables sans CLI. Déposé ici faute de mieux — **à déplacer**.

## Question posée

Faut-il formaliser un cycle en quatre temps — CDC → spécifications → implémentation
théorique → implémentation réelle — et affecter le bon agent à chaque étape ?

## Réponse courte

Le principe est bon (c'est un cycle en V, et trois niveaux existent déjà : `spec.md`
fonctionnel, le CDC technique, `docs/taches/` le suivi). Mais il faut être franc :
**les défauts trouvés le 21/07 n'auraient été évités par aucun document supplémentaire en
amont.**

La preuve est gênante : la **spec était plus précise que le code**. Son §10.4 §3 exigeait
« pour les produits qui ont un `supplier_ref` mais **pas encore de ligne dans
`product_fournisseur_price`** » — condition jamais codée. Et `fk_soc_fournisseur` était
disponible, ignoré. Le document amont existait et était juste ; **c'est le lien avec le code
qui a lâché.**

## Les quatre causes réelles

1. **L'implémentation a divergé de la spec sans que rien ne le signale.** Personne ne
   relisait l'un contre l'autre.
2. **« ✅ testé » écrit sans dire quels cas.** T6 : deux tests, tous deux sur des cas devant
   **réussir**. Le cas décisif — le garde-fou doit **refuser** — n'a jamais été joué, et il
   était cassé.
3. **Chaque nouvelle porte d'entrée a réimplémenté un bout de la chaîne** (CLI, upload,
   journal, fiche unitaire, cron) → voir [T9](T9-chaine-unique.md).
4. **Aucun test ne vérifiait qu'un garde-fou bloque.**

Une étape « implémentation théorique » ne corrige aucun des quatre. Elle ajoute un document
de plus à désynchroniser.

## Proposition : trois niveaux, avec une porte de sortie dure

| Niveau | Porte de sortie |
|---|---|
| **Spec** (métier) | Les hypothèses sont **confrontées aux données réelles**, pas supposées |
| **Ticket** (technique) | Critères d'acceptation écrits en cas testables, **dont au moins un qui doit ÉCHOUER** |
| **Implémentation** | Le suivi dit **comment** c'est vérifié, pas seulement que c'est fait |

La seule nouveauté qui compte : **le cas négatif écrit avant de coder.** « Une grille plus
ancienne doit refuser » tenait en une ligne dans T6 ; le bug serait mort à la naissance.

**Sur la confrontation aux données** : j'ai affirmé deux fois dans la même session qu'une
source n'existait pas — la gamme, puis `fk_soc_fournisseur`. Les deux fois, une requête de dix
secondes m'a démenti. *Une spec rédigée sans accès à la base produit des hypothèses fausses
avec beaucoup d'assurance.*

**Doser au risque** : A3 était une ligne de code mais méritait un long cadrage ; A4 était
l'inverse. Quatre étapes uniformes coûteraient plus qu'elles ne rapporteraient.

## Sur « le bon agent par étape »

L'intuition est juste, mais le facteur discriminant n'est pas le modèle — c'est **le droit de
vérifier**.

- **Cadrage** : conversationnel, mais avec accès **lecture** à la base. Sinon il invente.
- **Audit** : le meilleur rendement de la session. Quatre agents indépendants, en parallèle,
  consigne adversariale (« cherche ce qui est faux, distingue CONFIRMÉ de SUPPOSÉ »). Ils ont
  sorti la pompe à chaleur à 10,14 €, les 16 prix catalogue, la CSRF absente. Un agent
  relisant son propre code n'aurait rien vu : je venais de déclarer T6 terminé.
- **Implémentation** : contexte complet + discipline capture/restauration — c'est là que j'ai
  fauté deux fois, en capturant des compteurs au lieu des valeurs.
- **Test des tests** : la **mutation** (réintroduire le bug, vérifier que le test passe au
  rouge) devrait être systématique. Un vert non éprouvé ne prouve rien. Fait pour A4 :
  5 assertions rouges à la réintroduction du bug.

## Deux règles proposées à l'adoption

1. **Aucun ticket ouvert sans son cas négatif** — ce que la fonctionnalité doit refuser.
2. **Aucun ticket passé à `Fait` sans la liste des cas joués.**

Plus : une **revue adversariale déclenchée par le risque**, non à date fixe — dès qu'une
fonctionnalité touche un prix en base. C'est le seul endroit où une erreur coûte de l'argent
réel.

## À affiner avec Yann

- Où vit ce ticket (« projet PM ») et quel est le périmètre de ce projet ?
- Les deux règles sont-elles adoptées telles quelles, ou trop lourdes pour les petits tickets ?
- Le seuil de déclenchement d'une revue adversariale : « touche un prix » est-il le bon
  critère, ou faut-il l'élargir (touche une donnée client, une commande) ?
- Faut-il rétro-appliquer la relecture spec ↔ code aux parties déjà livrées, ou seulement
  aux nouvelles ?

## Journal

- 2026-07-21 — ouvert. Échange consigné intégralement ci-dessus. Aucune règle appliquée pour
  l'instant : en attente de l'arbitrage de Yann.
