# AdvancedTakePOS

Module Dolibarr (v19+, cible v24) qui porte **par hooks** les personnalisations TakePOS
des magasins Pichinov (Serious Connection, Argonaute, PecheCenter), sans aucune modification du cœur.
Chaque fonction est derrière une constante `ADVANCEDTAKEPOS_*`, activable dans la page de réglages du module.

## Fonctions

### Vignettes et grille produits
- **Vignettes** : stock (entrepôt du terminal + total, « (S) » pour un service), prix public niveau 1 et % d'écart
  au niveau réel du client, vignettes sans image, police réduite.
- **Grille** : nombre de produits par appareil (mobile, tablette, poste), presets, pagination ‹ ›, pleine largeur
  quand les catégories sont masquées, catégorie racine par caisse.
- **Catégories** : couleur de la catégorie sur sa vignette, fil d'Ariane, retour à la catégorie après une recherche.

### Recherche
- Mot par mot dans le libellé, la référence, le nom du fournisseur, les valeurs d'attributs (variantes) et les
  caractéristiques ; nombre de produits trouvés.
- Codes secondaires (`ADVANCEDTAKEPOS_ALT_BARCODES` : prix fournisseurs, codes actifs du module multibarcode,
  champs complémentaires, table de correspondance) ; UPC 12 chiffres ↔ EAN 13 ; le scan suivant remplace le précédent.
- Familles vides (`ADVANCEDTAKEPOS_FAMILY_EXPAND`, module productfamily) : une famille en vente sans stock disparaît
  des résultats, ses déclinaisons en vente sont proposées à sa place (stock décroissant, jamais d'ajout direct).
- Lecture de code-barres par l'appareil photo sur téléphone et tablette (BarcodeDetector, sinon ZXing).
- Pas de clavier virtuel sur le champ de recherche des écrans tactiles (douchette).

### Vente et lignes
- **Saisie de ligne** : 4 modes (natif, perspective, popup, popup + clavier réduit) ; popup Qté / Prix / Remise,
  remise plafonnée à 100 %, 3 politiques prix / remise, ligne facturée au prix de référence (écart en remise).
- Bouton C qui remet la ligne par défaut, Description de ligne (aussi sur le ticket), prix unitaire TTC, colonne
  du prix de référence, lignes verrouillées une fois la vente réglée.
- **Barre de titre** : niveau de prix « N - Nom » à côté du client, bouton client bien visible, total TTC restant
  dû, date et devise masquables, barre allégée.
- **Fiches en popup** : produit (onglet d'ouverture réglable, Stock par défaut) et client (onglet Client).
- **Paniers** : nom du client sur l'onglet, onglet pour la vente fractionnée en attente, suppression réelle du
  ticket brouillon, bouton Envoyer (PDF ou ticket par e-mail).
- **Règlement** : confirmation avant encaissement, annulation du dernier règlement partiel, aide aux avoirs
  appliqués, bouton « Crédits disponibles » grisé quand le client n'a aucun crédit (montant affiché sinon),
  règlement par bon d'achat scanné (module giftvoucher).
- **Commande + acompte** : les articles à commander du ticket (cochés d'office et marqués d'une pastille rouge quand le
  stock de la caisse ne les couvre pas) partent dans une commande du client de la vente (client de passage refusé), avec
  une facture d'acompte numérotée AC… (30 % proposé, réglable, jamais 0). L'acompte reste une facture à part : dans le
  ticket, c'est une ligne affichée sous les articles emportés, et le reste dû comme la fenêtre Règlement de TakePOS
  comptent ticket + acompte (chaque montant règle d'abord le ticket, puis l'acompte). Les deux règlements comptent dans
  la clôture ; l'acompte réglé devient un crédit du client. Reçu d'acompte avec le bon de commande (mention réglable).
- **Statut de la caisse** dans l'en-tête (non ouverte / ouverte / clôturée), à jour après une clôture ou une
  réouverture ; terminal imposé à l'ouverture ; fenêtres ajustées à leur contenu, Échap pour fermer.
- **Ouverture** (`ADVANCEDTAKEPOS_CLOSING_AID`) : décompte des billets et pièces, prérempli avec le fond laissé à
  la dernière clôture ; son total devient le fond de caisse.
- **Clôture** : décompte (colonnes Ouverture et Laissé, fond laissé, remise en coffre), pointage des paiements
  carte et des chèques du jour, autres modes de paiement, récapitulatif, montants enregistrés par caisse ;
  décompte imprimable depuis la fiche de clôture. Le formulaire du cœur enregistre la clôture légale (blockedlog).
- **Tiroir commun** (`ADVANCEDTAKEPOS_DRAWER_GROUP`, ex. `1,2`) : une ouverture et une clôture pour plusieurs
  caisses ; chacune garde sa clôture légale, la première du réglage porte l'écart du tiroir.
- **Mouvements de caisse** (`ADVANCEDTAKEPOS_CASH_MOVES`) : apport (virement Coffre → Caisse), prélèvement
  (Caisse → Coffre), dépense (paiement divers, catégories `ADVANCEDTAKEPOS_EXPENSE_CATEGORIES`), détail en billets
  et pièces en option ; ils entrent dans le théorique de la clôture. Compte du coffre :
  `ADVANCEDTAKEPOS_SAFE_ACCOUNT`. Virement de la remise en coffre à la clôture : `ADVANCEDTAKEPOS_CLOSING_TOSAFE`.
- **Boutons** : quand il y a deux pages, Mouvements, Rapport et Clôturer la caisse sont regroupés en deuxième page.

### Couleurs de la marque
- `ADVANCEDTAKEPOS_BRAND_PRIMARY`, `_ACCENT`, `_SOFT` : couleurs du magasin, appliquées aux boutons de TakePOS
  (`ADVANCEDTAKEPOS_BRAND_THEME`), aux écrans de caisse du module et au décompte imprimé. Teintes dérivées
  calculées pour rester lisibles (contraste WCAG). Le rouge de suppression, les couleurs des catégories et les
  états de la caisse ne changent pas.

## Structure

- `class/actions_advancedtakepos.class.php` — tous les hooks (`completeAjaxReturnArray`, `printFieldList*`,
  `completeJSProductDisplay`, `completeTakePosInvoiceHeader`, `ActionButtons`, `TakeposReceipt`,
  `formObjectOptions`, `completePayment`…), CSS généré, ouverture automatique des caisses d'un tiroir commun.
- `core/triggers/` — trigger du module.
- `js/` — `editpopup.js.php`, `editinline.js.php` (modes de saisie), `linedesc.js.php` (Description de ligne),
  `catnav.js.php` (fil d'Ariane), `camscan.js.php` + `zxing-library.min.js` (appareil photo),
  `cashclose.js.php` (ouverture, clôture, mouvements de caisse, fiche clôturée).
- `ajax/` — `updatepriceline.php`, `resetline.php`, `deletesale.php`, `linedesc.php`, `sendchoice.php`,
  `cancelpayment.php`, `giftvoucher.php`, `cashclose.php` (données, détail, impression, remise en coffre),
  `cashmove.php` (mouvements de caisse), `orderdeposit.php` (commande + acompte).
- `lib/` — `advancedtakepos_cash.lib.php` (tiroir commun, décomptes, mouvements, virements),
  `advancedtakepos_orderdeposit.lib.php` (commande + acompte, conversion de l'acompte en crédit),
  `advancedtakepos_brand.lib.php` (couleurs de la marque).
- `admin/setup.php` — réglages ; `core/modules/modAdvancedTakepos.class.php` — descripteur (n° 500124).
- Données : `documents/advancedtakepos/cashclose`, `cashopen`, `cashmove` (détails des décomptes et lien
  caisse / jour / écritures des mouvements).

## Déploiement

`htdocs/custom/advancedtakepos/`, puis activation dans Accueil → Modules et réglages du module.
Déployé sur erpdev.seriousconnection.com, erpdev.argonaute.eu et erpdev.pechecenter.com (Dolibarr v24).
