# Q3 — Fiches fournisseur ACWA / FILTRINOV créées par l'outil

**Statut** : À arbitrer par Yann

## Constat
Deux fiches société ont été créées pendant le développement pour permettre l'ingestion :

```
rowid 5510  ACWA       code SU-ACWA       fournisseur=1  actif
rowid 5511  FILTRINOV  code SU-FILTRINOV  fournisseur=1  actif
```

Elles portent aujourd'hui des lots réels (ACWA 248 lignes, FILTRINOV 108 lignes).

## Question
Ces deux fournisseurs existaient-ils déjà dans Dolibarr sous un autre nom ou une autre entité
commerciale (raison sociale différente, groupe) ? Si oui, il faut **fusionner** plutôt que
garder deux fiches — sinon les commandes et l'historique achat partiront sur la mauvaise.

Aucune fiche homonyme n'a été trouvée, mais l'homonymie n'est pas un critère suffisant.

## Critère de fin
Yann confirme que ces fiches sont les bonnes, ou indique les fiches cibles pour fusion.

## Journal
- 2026-07-21 — question rouverte, état des fiches vérifié en base.
