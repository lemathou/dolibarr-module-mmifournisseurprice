# Suivi d'implémentation — CDC et spec

Où en est **chaque exigence écrite**, et **comment ça a été vérifié**. Un ✅ sans preuve de
vérification n'a pas sa place ici : c'est précisément ce qui a fait passer T6 pour terminé
alors que son garde-fou principal ne tenait pas.

Deux sources d'exigences :
- **CDC** `../CDC-refonte-pages-menus.md` — chantier pages & menus (T0…T9).
- **Spec** `~/projects/supplier-prices/spec.md` — cadrage amont (pipeline, matching, hausses).

Légende : ✅ vérifié · ⚠️ livré mais partiel ou à confirmer · ❌ non implémenté · 🔒 bloqué

---

## CDC — chantier pages & menus

| # | Exigence | État | Vérifié comment |
|---|---|---|---|
| T0 | Qualification du journal préfixée du **vrai** fournisseur | ✅ | 126 lignes rétro-corrigées ; test unitaire `buildLabel()` couvre la régression (`mmifp_selftest.php`) |
| T1 | Staging rétrogradé en sous-menu | ✅ | Navigation testée en dev (curl, compte karl) |
| T2 | Overview = synthèse fournisseurs + derniers lots | ✅ | Chiffres de couverture confrontés à ceux du journal sur le même lot |
| T3 | Import guidé aperçu → validation | ⚠️→✅ | XLSX vérifié le 16/06. **PDF seulement le 21/07** : conforme au CLI (108 lues / 105 en staging), mais a révélé un en-tête de lot incohérent → corrigé (`2e0ac42`). Aperçu sans écriture : vérifié par comparaison de compteurs |
| T4 | Filtres fournisseur + rubrique | ⚠️ | 2 axes sur 3 en place et testés. **La gamme manque** → [Q1](Q1-gamme.md). Filtre fournisseur sur les marges non arbitré → [Q2](Q2-filtre-fournisseur-margin.md) |
| T5 | Saisie manuelle des hausses | ✅ | Bloc existant vérifié, rien à coder |
| T6 | Provenance par date + projection auto | ⚠️→✅ | **Critères sur-déclarés au départ.** Voir détail ci-dessous |
| T7 | Correctifs d'audit | 🔄 | A1–A4 faits, A5/A6 restants ; B, C, D à faire |
| T8 | Doc utilisateur & aide interactive | ❌ | À cadrer, après T7 |
| T9 | Chaîne unique « traiter le lot » | ❌ | Cause racine identifiée, non entamée |

### T6 en détail — pourquoi le ✅ initial était faux

| Critère | Déclaré le 16/06 | Réel |
|---|---|---|
| Grille plus récente → applique | ✅ | ✅ |
| Même date → saute | ✅ | ✅ |
| Retouche manuelle protégée | ✅ | **Ne tenait que sur le chemin cron.** La fiche unitaire le contournait (`$policy` omise) ; le raccourci par empreinte ne regardait jamais le prix réel. Corrigé `1577c60` |
| Run unique | ✅ | ✅, mais `auto_applied_at` est posé même en erreur ou lot partiel → [C3](C3-auto-applied-at.md) |
| **Grille plus ancienne → refuse** | *absent du jeu de tests* | **Était cassé.** Corrigé `1577c60`, testé |

Les deux tests joués ne vérifiaient que des cas devant **réussir**. Un garde-fou se teste en
vérifiant qu'il **refuse** — voir [F2](F2-tests-unitaires.md).

---

## Spec — pipeline d'ingestion (§10)

| § | Exigence | État | Note |
|---|---|---|---|
| 10.4 §1 | Match EAN strict | ✅ | 159 lignes. Réserve : `normalizeEan` accepte 8–14 chiffres sans clé de contrôle ; 38 lignes portent le placeholder `0000000000000` |
| 10.4 §2 | Match `(fk_soc, ref_fourn)` sur ligne tarif | ✅ | 350 lignes, **0 faux positif** mesuré. Égalité stricte : la normalisation ne gagnerait que 11 lignes |
| 10.4 §3 | Match `supplier_ref` sur produit **sans ligne tarif** | ⚠️ **divergence** | Le code ignorait la condition « sans ligne tarif » **et** le champ `fk_soc_fournisseur`. Corrigé le 21/07 : la paire fournisseur+réf est désormais exigée ; le comportement non scopé devient une option désactivée. **La spec est à réécrire** → voir ci-dessous |
| 10.4 §4 | Fuzzy libellé (seuils 0,90 / 0,70) | ⚠️ | Implémenté mais quasi inopérant : 27 lignes, blocking sur le 1er token trop strict. Faiblesse connue non traitée |
| 10.5 | Workflow « demande de création produit » | ❌ | Table `mmifp_product_creation_request` **absente**, aucun écran. Non entamé |
| 10.6 §3 | Dry-run des hausses avec impact volumétrique | ❌ | Non implémenté |
| 10.6 §5 | Trace `mmifp_supplier_hike_application` | ❌ | Table **absente**. La traçabilité passe aujourd'hui par `mmifp_price_application` (journal), ce qui couvre le besoin autrement |

### Divergence à acter dans la spec (§10.4 §3)

La spec décrit une stratégie que le code n'implémente plus de la même façon. **Décision Yann
du 21/07** : le rapprochement par référence seule, sans contrôle du fournisseur, est
désactivé par défaut et optionnel avec avertissements. La spec doit être mise à jour pour
refléter :
1. la paire `(fk_soc_fournisseur, supplier_ref)` est exigée ;
2. la condition « produit sans ligne tarif » de la spec n'a jamais été codée et ne concerne
   que **3 produits** — son intérêt est à reconsidérer ;
3. l'option `MMIFP_MATCH_SUPPLIER_REF_CROSS_SOC` existe, désactivée, et ses résultats ne
   peuvent jamais créer de ligne tarif.

---

## Tables : déclarées par la spec vs réelles

| Table | État |
|---|---|
| `mmifp_crawl_batch`, `mmifp_crawl_staging`, `mmifp_negotiated_price` | ✅ |
| `mmifp_supplier_hike`, `mmifp_supplier_famille`, `mmifp_margin_rule` | ✅ |
| `mmifp_price_application`, `mmifp_supplier_profile` | ✅ |
| `mmifp_product_creation_request` | ❌ absente (§10.5 non entamé) |
| `mmifp_supplier_hike_application` | ❌ absente (couvert autrement par le journal) |
| `mmifp_supplier_hike_rule` | ❌ absente — la spec la nomme ainsi, le code utilise `mmifp_supplier_hike`. **Divergence de nommage à acter** |

---

## Phases de la spec

| Phase | Objet | État |
|---|---|---|
| 1 | Cadrage du référentiel tarifaire | ✅ |
| 2 | Industrialiser l'ingestion fournisseurs | 🔄 9 fournisseurs sur 17 → [E1](E1-hausses-non-chargees.md), [E2](E2-fournisseurs-partiels.md), [E3](E3-fournisseurs-non-demarres.md) |
| 3 | Multi-sourcing & arbitrage achat | ❌ non ouverte |
| 4 | Pricing de vente + veille concurrentielle | ⚠️ règles de marge et aperçu prix de vente existent ; la veille n'est pas ouverte |
| 5 | Analyse ventes (marge × volume) | ❌ non ouverte |
| 6 | Décision stack | ❌ non ouverte |

---

## Journal

- 2026-07-21 — créé à la demande de Yann (« tu consignes bien ce que tu valides du cahier des
  charges ? »). La réponse était **non** : le CDC affirmait encore T3 ✅ et T6 ✅ avec un
  « ✅ garde-fou » que l'audit avait démenti. Ligne de statut du CDC corrigée, critères T6
  révisés, divergences avec la spec recensées ici.
