# A4 — Cellule prix/remise illisible → net = catalogue (silencieux)

**Statut** : **Fait** — 2026-07-21 · commit `7adc678` · **Priorité** : P0 · **Effet** : prix d'achat surévalué
**Note** : correctif à plus fort levier de tout l'audit.

## Ce qui est cassé
`class/mmifp_generic_xlsx_parser.class.php:194-200` et `num()` `:398-409`.
`num()` renvoie `null` aussi bien pour une cellule **vide** que pour une cellule **non
parsable** ; la cascade retombe alors sur le prix catalogue, au prix fort.

## Cas réels (16 articles, tous UNMATCHED donc non projetés)
- **6 CF GROUP** : colonnes net et remise à `#N/A` (formules non résolues dans le fichier
  source) — ex. `IP4` à 565,20 € au lieu d'environ 315 €.
- **10 POOLSTAR** : remise vide ou textuelle (« Pa Net ») — dont les robots Beatbot, ex.
  `RO-AQUASENSE/ULT2` à 3 208 € au lieu d'environ 2 406 €.

## Cible
`num()` doit distinguer « vide » de « non parsable ». Une cellule non vide et non numérique
dans une colonne prix ou remise → ligne en erreur, jamais un net au prix catalogue.

Couvre du même coup les cas non gérés : espace insécable étroit U+202F (Excel FR récent),
`%` littéral, format anglo-saxon `1,234.56`, négatifs entre parenthèses.

Les trois autres `num()` (`ccei:299`, `fluidra:204`, `filtrinov:154`) sont des copies plus
pauvres → à factoriser.

## Critère de fin
Un fichier contenant `#N/A` ou du texte en colonne prix produit un **refus visible dans
l'aperçu**, pas un import au prix catalogue.

## Journal
- 2026-07-21 — identifié par l'audit, 16 articles confirmés en base.
- 2026-07-21 — **corrigé** (`7adc678`). `num()` distingue désormais float / null (vide) /
  false (renseigné mais illisible). Une ligne portant un prix exploitable dont une cellule
  prix ou remise est illisible est **écartée avec son motif**, jamais tarifée au catalogue.
  Seconde règle pour l'archétype « catalogue × remise » (POOLSTAR) : remise absente → net
  incalculable → ligne écartée.
  Conversions ajoutées : insécable étroit U+202F (Excel FR), EUR/$/£, `%` littéral, format
  anglo-saxon `1,234.56`, négatifs entre parenthèses.
  Restitution en **trois** points : bandeau détaillé dans l'aperçu d'import (avant validation),
  sortie CLI, et `log` du lot (la trace survit à l'import).
  Faux positifs écartés : rejet uniquement si la ligne portait vraiment un prix (sinon les
  en-têtes répétés et séparateurs de section de JM produisaient 9 fausses alertes) ; et « NET »
  en colonne remise est reconnu comme « pas de remise ».
  **Mesuré sur les fichiers réels**, totaux conservés : ACWA 248+0 · APF 16827+0 · JM 40+0 ·
  CF GROUP 739+**6** · POOLSTAR 282+**10**. Les 16 lignes de l'audit sont couvertes.
  Base de dev restaurée à l'identique après test.
- 2026-07-21 — **effet de bord favorable, à confirmer sur [A6](A6-doublons-reference.md)** :
  la ligne POOLSTAR `SP-HLKITBYPASS` (Spa Holl's) étant désormais écartée, un ré-import
  rendrait au Poolex son vrai prix **83,08 €** au lieu des **79,00 €** hérités du doublon.
  La base de dev porte encore la valeur erronée (état d'origine restauré après test).
