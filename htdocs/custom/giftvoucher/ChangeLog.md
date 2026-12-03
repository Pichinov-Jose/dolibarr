# Changelog giftvoucher

## 1.3.0 (03/12/2026)

- **Ticket du bon : historique complet** des utilisations (date, facture, montant utilisé, solde après)
  et des annulations ou réactivations.
- **Ticket du bon : « Code du bon : … » sur une ligne**. Imprimé en caisse (impression directe, rendu à
  largeur fixe), le code débordait et était coupé au bord du ticket. Il passe de 22 à 20 px et sa
  police se réduit si le code est plus long. Même traitement pour le nom du titulaire et les deux
  premières lignes du texte du QR code (« Toute la boutique en ligne », adresse du site). En dessous de
  10 px, le texte reprend sa taille et passe à la ligne : jamais coupé.
- **Factures liées** (objets liés) : le bon est lié à la facture qui l'a vendu et à chaque facture
  réglée avec lui. Sur la facture, le bloc « Objets liés » montre le bon, son rôle (vendu sur cette
  facture, ou montant utilisé), sa valeur et son état ; sur la fiche du bon, les factures. À la
  réactivation du module, les bons existants sont liés à leurs factures.
- **Événements de l'agenda** : `GIFTVOUCHER_CREATE`, `GIFTVOUCHER_USE`, `GIFTVOUCHER_CANCEL`,
  `GIFTVOUCHER_REOPEN`, `GIFTVOUCHER_DELETE` et `GIFTVOUCHER_RESTORE`, déclarés dans les événements
  automatiques de l'agenda et activés à leur première déclaration. Les derniers événements s'affichent sur la fiche du bon. Le lien
  et l'événement ne bloquent jamais une vente ni un encaissement.
- **Règlement par bon supprimé : le montant revient sur le bon** (trigger `PAYMENT_CUSTOMER_DELETE`, par
  exemple « Annuler le dernier règlement » en caisse). Avant, le bon restait consommé et le client
  perdait sa valeur. Le montant retiré par ce règlement revient sur le solde (sans dépasser la valeur
  d'origine), un bon consommé redevient en cours, l'historique porte une ligne « Règlement … supprimé :
  montant rendu au bon » et l'événement `GIFTVOUCHER_RESTORE` va dans l'agenda. La restitution se fait
  dans la transaction de la suppression : si elle échoue, le règlement n'est pas supprimé. Un règlement
  n'est rendu qu'une fois.
- **Suppression protégée** : un bon qui a déjà servi ne peut plus être supprimé (bouton grisé, refus
  dans `delete()`, retour -2) ; on l'annule. Avant, la suppression effaçait le bon et son historique
  sans laisser de trace.
- Fiche : un échec d'annulation ou de réactivation est affiché.
- `create()` et `delete()` : paramètre `$notrigger` ; `redeem()` : option `notrigger` ; nouvelles
  méthodes `hasBeenUsed()`, `linkInvoice()`, `restorePayment()`, `fireEvent()`, `getInvoiceRef()`, `formatAmount()`.
- Mise à jour : désactiver puis réactiver le module (déclaration des événements, liens des bons
  existants).

## 1.2.0 (02/12/2026)

- **Solde sur le même bon** (réglage « Utilisation partielle », `GIFTVOUCHER_PARTIAL_USE`, éteint par
  défaut) : chaque utilisation retire le montant réglé du solde (`amount_remaining`) ; le bon garde son
  code jusqu'à épuisement. Plus besoin d'un nouveau bon pour le reliquat (advancedtakepos doit
  s'adapter avant qu'on allume le réglage). Sur facture classique, seul le montant réglé est utilisé.
- **Historique du bon** (table `llx_giftvoucher_use`) : utilisations (date, montant, solde après,
  facture, règlement, client de la vente, vendeur, dérogation), annulations et réactivations. Sur la
  fiche du bon et la page Scanner. À la réactivation du module, une ligne est reprise pour chaque bon
  déjà consommé.
- **Contrôle du titulaire des bons nominatifs** (réglage `GIFTVOUCHER_HOLDER_CHECK`, éteint par
  défaut) : un bon présenté pour un autre client que son titulaire est refusé sauf dérogation du
  vendeur (case sur la page Scanner, « CODE! » dans le numéro d'un règlement), inscrite dans
  l'historique.
- **Ticket du bon** : nom du titulaire d'un bon nominatif ; solde et valeur d'origine d'un bon entamé.
- Liste : colonne Solde et total des soldes ; fiche tiers : total encore valable calculé sur les soldes.
- `redeem()` : 5e paramètre (montant) et 6e (options : client, dérogation, note) ; nouvelles méthodes
  `getRemaining()`, `isPartiallyUsed()`, `isOtherHolder()`, `getThirdpartyName()`, `getHistory()`.
- Mise à jour : désactiver puis réactiver le module (colonne de solde, table d'historique, reprise).

## 1.1.2 (28/11/2026)

- Ticket du bon (`giftvoucher_print.php`) : le code du bon est imprimé en clair sous le code-barres
  (« Code du bon : BA2611-0006 »). Le générateur de code-barres n'écrit pas le texte sous les barres :
  le code n'apparaissait nulle part en clair, impossible à lire ou à saisir à la main.

## 1.1.1 (28/11/2026)

- Émission automatique à la vente : seules les factures standard (type 0) créent des bons. Un
  avoir qui rembourse une vente de « chèque cadeau » (ligne BON CADEAU à montant négatif) créait
  un bon OUVERT de montant négatif, en plus du bon d'origine resté valable. Les lignes de quantité
  ou de montant nul ou négatif sont aussi ignorées. Le bon d'origine d'une vente remboursée reste
  à annuler à la main (fiche du bon, « Annuler »).
- Note du bon émis à la vente : « Vendu sur » donne le numéro définitif du ticket (newref) et non
  plus la référence provisoire « (PROV-POS2-0) », imprimée sur le bon.

## 1.1.0 (04/11/2026)

Bons nominatifs, repris de la copie d'Argonaute (commit ea370c9c329 du 24/09/2026 sur
`argonaute-dev-24`) et corrigés :

- Page Scanner : bandeau avec le nom du titulaire d'un bon nominatif, sans blocage.
- Fiche tiers : ligne « Bons d'achat et chèques cadeaux » avec les bons du client et le total
  encore valable (hook `formObjectOptions`, contexte `thirdpartycard`).
- Le client par défaut d'une caisse TakePOS n'est pas traité comme titulaire
  (`giftvoucherIsNominative()`).
- Corrections par rapport à la copie d'Argonaute : le hook renvoie 0 (avec 1, il masquait les
  attributs supplémentaires de la fiche tiers et la sortie des autres modules) ; l'encart est une
  ligne du tableau de la fiche, et non un tableau glissé dedans ; il n'apparaît qu'en consultation,
  pas en édition ; la validité se calcule avec `isRedeemable()`, comme partout ailleurs.
- Mise à jour depuis 1.0.x : désactiver puis réactiver le module (déclaration du hook).

## 1.0.2 (04/11/2026)

- `redeem()` accepte un 4e paramètre facultatif, `$fk_paiement` : le règlement qui consomme le bon
  est enregistré dans la même mise à jour que la consommation. Le trigger de règlement l'utilise.
  Un module appelant (advancedtakepos, bon expiré accepté en geste commercial) n'a plus besoin
  d'écrire lui-même dans `llx_giftvoucher`.
- Après `redeem()`, l'objet porte aussi l'utilisateur, la facture et le règlement de la consommation.
- Correctif : la classe charge elle-même `date.lib.php`. Sans date de validité saisie, `create()`
  appelle `dol_time_plus_duree()`, que Dolibarr ne charge pas toujours (validation d'une vente
  TakePOS, ligne de commande) : l'émission automatique à la vente pouvait finir en erreur fatale.
- README : les points du module sur lesquels s'appuient les autres modules (classe, statuts,
  trigger, clés de langue, impression).
- En-têtes : ligne de copyright harmonisée, en-tête ajouté à `scripts/enable.php`.

## 1.0.1 (03/11/2026)

- Ticket du bon au style du ticket de caisse : logo de la société, coordonnées et SIRET, police
  Roboto en gras, type et montant en gros caractères, dates alignées, remerciement.
- QR code du site avant le remerciement : celui du pied du ticket de caisse (réglage
  `TAKEPOSDIRECTPRINT_QRURL` du module takeposdirectprint, lu par `takeposdirectprintQr()`),
  seulement si ce module est actif.
- Rendu identique en impression directe (takeposdirectprint) et dans la boîte d'impression du
  navigateur.

## 1.0.0 (18/09/2026)

- Premier module : table `llx_giftvoucher`, liste, fiche, page Scanner, ticket 80 mm avec
  code-barres Code 128, réglages.
- Émission à la main (masque de numérotation) ou automatique à la vente du produit « chèque
  cadeau » : un bon par unité, au TTC de la ligne (trigger `BILL_VALIDATE`).
- Consommation par la page Scanner, par la fiche, ou par un règlement BONACH portant le code du bon
  dans le champ « Numéro » (trigger `PAYMENT_CUSTOMER_CREATE`, qui refuse un bon inconnu, consommé,
  annulé ou expiré). Double emploi bloqué en base.
- Suivi de la consommation : date, utilisateur, facture et règlement.
- Reprise des 2 629 bons Kezia de PecheCenter, codes-barres d'origine conservés.
