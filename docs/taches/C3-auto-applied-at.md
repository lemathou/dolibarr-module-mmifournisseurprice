# C3 — `auto_applied_at` posé sans consulter les erreurs

**Statut** : À faire · **Priorité** : P2 · **Effet** : lignes jamais appliquées

## Ce qui est cassé
`class/mmifp_projector.class.php:409-411` — l'UPDATE qui pose `auto_applied_at` et
`status='PROJECTED'` est **inconditionnel** : `$r['errors']` n'est jamais consulté.

## Scénarios de perte sèche
- **Erreur en cours de lot** : `projectBatch` isole chaque ligne dans sa transaction, donc une
  ligne en erreur n'annule pas les autres — mais le lot est quand même marqué appliqué. Les
  lignes en échec ne seront **jamais** rejouées par le cron.
- **Lot partiellement rapproché** : le lot #13 a 79 lignes non rapprochées sur 104. Le cron en
  appliquerait 25, clôturerait le lot, et les 79 autres ne seraient jamais appliquées
  automatiquement même une fois rapprochées demain. **C'est le cas normal**, pas un cas limite.

## Cible
Ne poser `auto_applied_at` que si `errors == 0` **et** qu'il ne reste aucune ligne
rapprochable non traitée. Sinon laisser le lot armé et signaler.

## Sujet connexe (suspecté)
Réentrance : le SELECT des lots et l'UPDATE ne sont pas atomiques, et l'UPDATE n'est pas
conditionné par `AND auto_applied_at IS NULL`. Le verrou du cron Dolibarr ne couvre pas un
lancement CLI manuel concurrent.

## Critère de fin
Un lot partiellement rapproché reste armé après passage du cron et se complète au passage
suivant.

## Journal
- 2026-07-21 — identifié par l'audit, confirmé par lecture du code et état du lot #13.
