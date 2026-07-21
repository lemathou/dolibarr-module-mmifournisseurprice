# E2 — Fournisseurs ingérés partiellement

**Statut** : À faire · **Priorité** : métier

13 lots en base pour 9 fournisseurs. Plusieurs ne couvrent qu'une partie des sources connues.

- [ ] **CF GROUP** — seule la grille **DEL** est ingérée (lot 9).
      3 autres « Conditions Commerciales » à traiter : **CAB**, **AQX**, **SUR MESURE**.
      La reconnaissance classait CF GROUP en complexité « très élevée » pour cette raison
      (4 grilles selon typologie produit). Voir aussi la matrice configurateur CAB, restée
      en question ouverte dans `decisions-to-confirm.md`.
- [ ] **JM COVER** — 4 lots ingérés (bulles, hiver, volets hors-sol, accessoires) sur
      **17 fichiers** connus. Manquent notamment : volets immergés, X'TREM, bâches, barres,
      lames, tarifs transports, et les **promos mensuelles** (0326, 0426…).
      Classé « boss final » à la reconnaissance.
- [ ] **HYDRALIANS** — 2 marques ingérées (hayward, pentair) sur **5 fichiers « ldd »**,
      plus les versions datées « au 01 mai » (alkor, soprema) non traitées.
      Enjeu : le multi-marques et les mises à jour datées (→ la date d'application de T6
      prend tout son sens ici).
- [ ] **APF** — seul le catalogue est ingéré (16 827 lignes, lot 4).
      Le fichier **`APF_update.xlsx`** n'a jamais été traité. Archétype « base + update » :
      vérifier comment l'update doit se combiner au catalogue.
- [ ] **POOLSTAR** — seul le XLSX « Tarif général DERCYA » est ingéré (lot 5).
      Le **PDF PRO 05/2026** (21,6 Mo) est une seconde source à croiser.
      ⚠️ C'est aussi le seul fournisseur exposé au bug A4 (pas de colonne net directe).

## Critère de fin
Pour chaque fournisseur : soit toutes les sources utiles sont ingérées, soit on a acté par
écrit pourquoi une source est écartée.

## Journal
- 2026-07-21 — écart mesuré entre les lots en base et l'inventaire de la reconnaissance.
