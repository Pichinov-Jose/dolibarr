# Bons d'achat au porteur (giftvoucher)

Module Dolibarr (n° 500127, Pichinov) de **bons d'achat et chèques cadeaux au porteur**, identifiés
par un code-barres : émission à la vente ou à la main, encaissement par scan en caisse ou sur
facture, **blocage du double emploi**, suivi de la consommation et de l'expiration. Il a été écrit
pour la reprise de Kezia chez PecheCenter et tourne sur Dolibarr 24.

## Principe

- Un bon est une ligne de la table `llx_giftvoucher`. Son code (`ref`) est le code-barres imprimé
  (Code 128), unique par entité.
- Deux types : **chèque cadeau** (`gift`, vendu au client) et **avoir / bon de retour** (`credit`).
- Un bon a une **valeur d'origine** (`amount`) et un **solde** (`amount_remaining`, 1.2.0). Avec
  l'utilisation partielle, chaque utilisation retire le montant réglé du solde : le bon garde le
  même code jusqu'à épuisement, sans nouveau bon pour le reste.
- Statuts enregistrés : 1 en cours (solde disponible), 2 consommé (solde à zéro), 9 annulé.
  **« Expiré » n'est pas enregistré** : c'est un bon en cours dont la date de validité est passée.
  Il est calculé à l'affichage, dans le filtre de la liste et au scan.
- **Historique du bon** (table `llx_giftvoucher_use`, 1.2.0) : chaque utilisation (date, montant,
  solde après, facture, règlement, client de la vente, vendeur, dérogation éventuelle) et chaque
  annulation ou réactivation. Il s'affiche sur la fiche du bon et sur la page Scanner.
- Le double emploi est bloqué en base : l'utilisation est une mise à jour conditionnelle (le bon
  doit être ouvert et son solde inchangé). Si deux caisses scannent le même bon au même moment,
  une seule passe.

## Émission

- **À la main** : *Produits | Services > Bons d'achat > Nouveau*. Le code est calculé par le masque
  de numérotation (`BA{yy}{mm}-{0000}` par défaut) ou saisi.
- **Automatiquement à la vente** : on désigne un produit « chèque cadeau » dans les réglages. À la
  validation d'une facture qui le contient (vente TakePOS ou facture classique), le trigger
  `BILL_VALIDATE` crée **un bon par unité vendue**, au montant TTC unitaire de la ligne, rattaché
  à la facture d'émission et au tiers. Il ne recrée rien si la facture a déjà ses bons, et ne bloque
  jamais la validation.
- **Validité** : 12 mois pour un chèque cadeau, 6 mois pour un avoir (réglables), ou date saisie.

## Encaissement

1. **Page Scanner** (`giftvoucher_scan.php`) : pensée pour la douchette, champ en focus
   automatique. Elle affiche le solde (et la valeur d'origine si le bon est entamé), le statut, les
   dates et l'historique, puis utilise le bon en un clic, avec une référence de facture facultative
   et, en utilisation partielle, le montant à utiliser. Un bon expiré demande le bouton « geste
   commercial ». Un bon déjà consommé affiche la date et la facture de sa consommation.
2. **Fiche du bon** : Consommer (tout le solde, avec confirmation), Annuler, Réactiver (rend au bon
   toute sa valeur), Supprimer (seulement un bon qui n'a jamais servi, 1.3.0). Sous la fiche : solde,
   historique, factures liées et derniers événements de l'agenda (1.3.0).
3. **Facture classique** : règlement en mode « bon d'achat » (BONACH) avec le code du bon dans le
   champ « Numéro ». Le trigger `PAYMENT_CUSTOMER_CREATE` utilise le bon, le lie au règlement et à la
   facture (1.3.0) ; en utilisation partielle, seul le montant réglé est retiré du solde. Un bon inconnu, consommé,
   annulé ou expiré, ou un montant supérieur au solde, **fait échouer le règlement**. Un règlement
   BONACH sans numéro n'est pas contrôlé. Si le règlement est supprimé ensuite (1.3.0), le montant
  revient sur le bon (voir Factures liées et agenda).
4. **TakePOS** : la fenêtre de règlement de TakePOS n'a pas de champ « Numéro ». Le scan en caisse
   est apporté par le module **advancedtakepos** (réglage `ADVANCEDTAKEPOS_GIFTVOUCHER`) : le bouton
   Bon d'achat ouvre une fenêtre de scan, contrôle le bon, puis encaisse en BONACH le plus petit
   montant entre le solde du bon et le reste dû. Le trigger de giftvoucher utilise alors le bon.
   Sans utilisation partielle, le **reliquat** devient un nouveau bon créé par advancedtakepos ;
   avec, le solde reste sur le même bon. Sans advancedtakepos, on utilise le bon à côté, par la
   page Scanner.

Pour TakePOS, le mode BONACH doit être actif et chaque terminal doit avoir un compte bancaire pour
ce mode (`CASHDESK_ID_BANKACCOUNT_BONACH<terminal>`). Prendre un compte interne « Bons d'achat »
de **type compte courant, pas caisse** : un compte de type caisse refuse tout règlement autre qu'en
espèces, et TakePOS annule alors la vente entière.

## Bons nominatifs

Un bon peut porter un tiers (`fk_soc`) : le client à qui il a été vendu ou rendu, ou celui de la
reprise Kezia. Chez Argonaute, presque tous les bons sont nominatifs (586 sur 600) ; chez
PecheCenter, presque aucun.

- **Ticket du bon** : « Bon nominatif » et le nom du titulaire, encadrés sous le montant.
- **Page Scanner** : un bandeau donne le nom du titulaire, pour que le caissier vérifie.
- **Contrôle du titulaire** (réglage `GIFTVOUCHER_HOLDER_CHECK`, 1.2.0) : un bon nominatif présenté
  pour un autre client que son titulaire est refusé, **sauf si le vendeur l'accepte** — un proche
  présente souvent le bon à la place du titulaire. La dérogation est inscrite dans l'historique du
  bon (vendeur, date, vente, client).
  - Page Scanner : case « Le porteur n'est pas le titulaire : je l'accepte quand même », contrôlée
    quand une référence de facture est saisie (c'est elle qui donne le client) ;
  - facture classique : saisir le code suivi d'un point d'exclamation, `BA2612-0001!`, dans le champ
    « Numéro » du règlement ; le message de refus l'indique ;
  - caisse : confirmation dans la fenêtre de scan d'advancedtakepos (version qui le gère).
- **Fiche tiers** (consultation) : une ligne « Bons d'achat et chèques cadeaux » liste les bons du
  client (code, type, montant, validité, statut) et le total encore valable.
- Le **client par défaut d'une caisse TakePOS** (`CASHDESK_ID_THIRDPARTY<terminal>`) n'est pas un
  titulaire : un bon vendu ou rendu en caisse sans client choisi y est rattaché, il reste au
  porteur. Ni bandeau au scan, ni liste sur sa fiche.

## Factures liées et agenda (1.3.0)

- **Objets liés** : le bon est lié à la facture qui l'a vendu et à chaque facture réglée avec lui
  (table `llx_element_element`, type `giftvoucher`). Sur la facture, le bloc « Objets liés » affiche
  le bon, son rôle (« Vendu sur cette facture » ou « Utilisé : 12,00 € »), sa valeur et son état ; sur
  la fiche du bon, les factures. À la réactivation du module, les bons déjà enregistrés sont liés à
  leurs factures (facture de vente, factures de l'historique), si elles existent.
- **Événements** : création, utilisation, annulation, réactivation, suppression et montant rendu
  après la suppression d'un règlement déclenchent `GIFTVOUCHER_CREATE`, `GIFTVOUCHER_USE`,
  `GIFTVOUCHER_CANCEL`, `GIFTVOUCHER_REOPEN`, `GIFTVOUCHER_DELETE` et `GIFTVOUCHER_RESTORE`. Le module Agenda les inscrit, rattachés au bon et à son titulaire, avec le
  détail (montant, facture, solde après, client de la vente, dérogation). Ils sont déclarés dans
  *Agenda > Configuration > Événements automatiques* et activés à la première installation ; un
  événement décoché y reste décoché après une réactivation du module. Une reprise de données
  (`import_key` renseigné) n'en crée pas.
- L'utilisation et la création ne sont jamais bloquées par le lien ou l'événement (vente en caisse) ;
  un module à l'écoute peut en revanche refuser une annulation, une réactivation ou une suppression.
- **Règlement supprimé** : quand un règlement fait avec un bon est supprimé (`PAYMENT_CUSTOMER_DELETE`,
  par exemple « Annuler le dernier règlement » d'advancedtakepos), le montant qu'il avait retiré revient
  sur le solde, sans dépasser la valeur d'origine ; un bon consommé redevient en cours. L'historique
  porte une ligne négative « Règlement … supprimé : montant rendu au bon » et l'événement
  `GIFTVOUCHER_RESTORE` va dans l'agenda. La restitution est faite dans la transaction de la
  suppression : si elle échoue, le règlement reste. Un même règlement n'est rendu qu'une fois.
- **Suppression** : un bon qui a déjà servi (consommé, entamé, ou utilisé puis réactivé) ne peut plus
  être supprimé ; on l'annule. Son historique, ses liens et ses événements restent.

## Impression

`giftvoucher_print.php?id=<rowid>` produit un ticket de 80 mm autonome, au style du ticket de
caisse : logo de la société (*Configuration > Société*), coordonnées et SIRET, type de bon, montant
en gros caractères, code-barres Code 128 (généré par Dolibarr), dates d'émission et de validité,
note, QR code du site et remerciement. La page lance l'impression du navigateur à l'ouverture.
Un bon nominatif porte « Bon nominatif » et le nom du titulaire ; un bon entamé imprime son solde
en grand et sa valeur d'origine en dessous (1.2.0).
Depuis la 1.3.0, le ticket imprime l'**historique complet** du bon (date, facture, montant utilisé,
solde après, et les annulations ou réactivations). « Code du bon : … », le nom du titulaire et les deux
premières lignes du texte du QR code tiennent sur une ligne (police réduite si besoin, retour à la
ligne seulement en dessous de 10 px) : l'impression directe en caisse coupe ce qui dépasse.
Le bouton Imprimer de la fiche l'ouvre dans un nouvel onglet.

Avec le module **takeposdirectprint** (Epson TM, impression directe) :

- le **QR code** est celui du pied du ticket de caisse (réglages `TAKEPOSDIRECTPRINT_QRURL` et
  `TAKEPOSDIRECTPRINT_QRTEXT`, lus par `takeposdirectprintQr()`). Sans ce module, ou sans adresse
  réglée, il n'y a pas de QR code ;
- depuis takeposdirectprint 0.2.2, le bouton Imprimer de la fiche, ouverte depuis une caisse en
  impression directe, envoie le bon à l'imprimante de la caisse ;
- advancedtakepos imprime le bon de reliquat par `TPDP.printUrl()`. Les codes-barres sont redessinés
  en points entiers pour rester lisibles à la douchette.

Rien n'est à régler dans giftvoucher pour cela.

## Réglages

*Configuration > Modules > GiftVoucher > Réglages* :

| Réglage | Constante | Rôle |
|---|---|---|
| Masque des codes | `GIFTVOUCHER_CODE_MASK` | Numérotation des bons créés dans Dolibarr, `BA{yy}{mm}-{0000}` par défaut |
| Validité des chèques cadeaux | `GIFTVOUCHER_VALIDITY_MONTHS_GIFT` | En mois, 12 par défaut |
| Validité des avoirs | `GIFTVOUCHER_VALIDITY_MONTHS_CREDIT` | En mois, 6 par défaut |
| Mode de règlement « bon d'achat » | `GIFTVOUCHER_PAYMENT_MODE_ID` | id dans `llx_c_paiement` du mode BONACH : **il change d'une instance à l'autre** (109 à PecheCenter, 204 à Argonaute) |
| Produit « chèque cadeau » | `GIFTVOUCHER_PRODUCT_ID` | id du produit qui émet les bons à la vente ; 0 = pas d'émission automatique |
| Utilisation partielle | `GIFTVOUCHER_PARTIAL_USE` | Oui : le solde reste sur le même bon. Non (défaut) : le bon est consommé en entier, comme avant la 1.2.0. À activer avec une version d'advancedtakepos qui ne crée plus de bon de reliquat |
| Contrôle du titulaire | `GIFTVOUCHER_HOLDER_CHECK` | Oui : bon nominatif refusé pour un autre client, sauf dérogation du vendeur. Non (défaut) : pas de contrôle |

Le produit « chèque cadeau » n'est pas créé par le module. Le prendre à prix libre, avec la TVA
voulue (0 % à PecheCenter et à Argonaute). La TVA des bons est une question fiscale, à trancher
avec l'expert-comptable.

## Droits et menus

| Droit | id | Permet |
|---|---|---|
| Lire | 5001271 | Liste, fiche, impression |
| Créer / consommer | 5001272 | Création, scan, consommation, annulation, réactivation |
| Supprimer | 5001273 | Suppression d'un bon jamais utilisé (1.3.0) |

Menu de gauche *Produits | Services* : Bons d'achat (liste), Scanner un bon, Nouveau.

## Installation

1. Copier le dossier dans `htdocs/custom/giftvoucher`.
2. Activer le module dans *Configuration > Modules* (famille Produits). L'activation crée la table,
   ses index, les droits, les menus et les réglages par défaut. En ligne de commande :
   `php htdocs/custom/giftvoucher/scripts/enable.php`.
3. Vérifier la collation de `llx_giftvoucher` : la table est créée avec la collation par défaut de
   la base. Si elle diffère de celle des tables Dolibarr, les jointures échouent (erreur 1267) :
   `ALTER TABLE llx_giftvoucher CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
4. Régler l'id du mode BONACH de l'instance et, si besoin, le produit « chèque cadeau ».
5. Pour TakePOS : compte « Bons d'achat » sur chaque terminal (voir Encaissement), puis
   advancedtakepos pour le scan en caisse.

**Mise à jour** : copier les fichiers par-dessus, puis **désactiver et réactiver le module** :
- depuis une 1.0.x, pour enregistrer le hook de la fiche tiers (1.1.0) ;
- depuis une version antérieure à la 1.2.0, pour ajouter le solde (`amount_remaining`, rempli pour
  les bons existants) et la table d'historique (une ligne reprise pour chaque bon déjà consommé).
  En attendant, le code fonctionne : un bon sans solde enregistré vaut son montant s'il est ouvert ;
- depuis une version antérieure à la 1.3.0, pour déclarer les événements de l'agenda et lier les bons
  existants à leurs factures. En attendant, les nouveaux liens et événements sont créés, mais les
  événements ne sont pas inscrits dans l'agenda (non déclarés).

La table, les bons et les réglages sont conservés. En ligne de commande, la désactivation et la
réactivation doivent tourner dans **deux processus distincts** : `activateModule()` ne fait rien si
la configuration chargée voit encore le module actif.

## Utilisation par d'autres modules

advancedtakepos (scan du bon en caisse, bon de reliquat) s'appuie sur les points suivants. Ils
restent stables d'une version à l'autre ; tout changement est annoncé à ses mainteneurs avant
publication.

- **Classe `GiftVoucher`** : `fetch(0, $code)`, `isRedeemable()`, `create($user, $notrigger = 0)` et
  `redeem($user, $fk_facture = 0, $force = 0, $fk_paiement = 0, $amount = null, $options = array())`.
  Le 4e paramètre (1.0.2) lie le règlement au bon dans la même mise à jour que l'utilisation. Le 5e
  (1.2.0) est le montant utilisé (null = tout le solde ; ignoré sans utilisation partielle). Le 6e
  (1.2.0) : `socid` (client de la vente, pour le contrôle du titulaire), `holder_override` (dérogation
  du vendeur), `note`, et `notrigger` (1.3.0, pas d'événement). Retours : -2 consommé, -3 annulé,
  -4 expiré, -5 montant supérieur au solde, -6 titulaire différent (message complet dans `error`).
  Après succès, `last_used` donne le montant retiré. `create()` et `redeem()` lient le bon à la
  facture et déclenchent l'événement (1.3.0) ; `delete($user, $notrigger = 0)` renvoie -2 pour un
  bon qui a déjà servi (`hasBeenUsed()`).
- **Factures liées et événements (1.3.0)** : `linkInvoice($user, $fk_facture)` (un lien par facture),
  `restorePayment($user, $fk_paiement, $payref)` (montant d'un règlement supprimé rendu au bon),
  `fireEvent($user, $code, $label, $desc)`. Type d'objet `giftvoucher` dans `llx_element_element` et
  `llx_actioncomm` ; gabarit `tpl/linkedobjectblock.tpl.php` pour le bloc « Objets liés ».
- **Solde et titulaire (1.2.0)** : `getRemaining()` (solde), `isPartiallyUsed()`, `isOtherHolder($socid)`,
  `getThirdpartyName($socid)`. Un appelant lit le solde avec `getRemaining()`, pas `amount`.
- **Réglage `GIFTVOUCHER_PARTIAL_USE`** : à 1, un appelant ne crée plus de bon de reliquat (le solde
  reste sur le bon). À 0, le bon est consommé en entier, comme avant.
- **Dérogation par le numéro du règlement** : un code suivi de `!` dans `num_payment` vaut dérogation
  du vendeur ; le trigger retire le `!` du numéro enregistré.
- **Statuts** : `STATUS_OPEN` = 1 veut toujours dire « ouvert, solde encore disponible » (le filtre
  SQL `status = 1` reste valable), `STATUS_USED` = 2, `STATUS_CANCELED` = 9. Un statut nouveau, par
  exemple « expiré » enregistré, ne prendra jamais la valeur 1.
- **Propriétés** : `id`, `ref`, `amount` (valeur d'origine), `amount_remaining` (solde, 1.2.0),
  `type_voucher`, `status`, `date_emission`, `date_validite`, `date_exerce` (épuisement du solde),
  `fk_soc`, `fk_facture` et `fk_paiement` (dernière utilisation), `note_public`.
- **Trigger** : fichier `interface_99_modGiftvoucher_GiftvoucherTriggers.class.php`, priorité 99.
  Un trigger de priorité plus faible peut donc poser le code du bon dans `num_payment` avant lui.
- **Réglage** `GIFTVOUCHER_PAYMENT_MODE_ID` et **clés de langue** `GiftVoucherNotFound` (avec `%s`),
  `GiftVoucherAlreadyUsed`, `GiftVoucherCanceled`, `GiftVoucherExpired`.
- **Impression** : `giftvoucher_print.php?id=<rowid>`, page autonome qui appelle `window.print()`.

## Reprise de Kezia

Le chargeur ne fait pas partie du module : il appartient à la chaîne de migration Kezia. On reprend
**tous** les bons, consommés et périmés compris, pour trois raisons : repérer au comptoir un bon
déjà utilisé qu'on présente à nouveau, justifier en comptabilité les bons périmés jamais réclamés,
et garder les codes-barres d'origine.

- **PecheCenter** (17/09/2026, `import_key` `KZMIG20260917`) : 2 629 bons, dont 2 175 consommés avec
  leur date et 454 ouverts, parmi lesquels 160 encore valables (5 221,98 €). Le code est l'IDBA
  d'origine : les bons papier en circulation restent scannables.
- **Argonaute** (24/09/2026, `import_key` `KZBA20260924`, chargeur `loaders/load_bons.php`) : code
  `BA` + IDBA sur 6 chiffres, type tiré de `CHQ_Cadeau`, tiers et facture d'émission rattachés
  quand ils sont retrouvés.

Un bon repris est consommé (statut 2) quand Kezia porte une date d'exercice, en cours sinon.

## Limites connues

- Le statut « expiré » n'est pas enregistré : il se déduit de la date de validité.
- Contrôle du titulaire sur la page Scanner : seulement quand une référence de facture est saisie
  (sans elle, le client de la vente n'est pas connu ; le bandeau du titulaire reste affiché).
- Les bons de reliquat créés avant l'utilisation partielle restent des bons distincts.
- Un seul produit « chèque cadeau » par instance.
- La valeur d'un bon émis à la vente est le TTC de la ligne divisé par la quantité : une remise
  sur cette ligne diminue la valeur du bon.
- Depuis la 1.0.1, un QR code est imprimé en bas du bon, plus bas que le code-barres. Vérifier à la
  douchette qu'il ne gêne pas la lecture du code-barres.
- Pas encore de page de statistiques (passif des bons en cours, bons périmés non réclamés).
- Les bons repris de Kezia n'ont pas d'événements dans l'agenda (seulement leurs liens aux factures
  retrouvées). La suppression d'une facture retire ses liens avec les bons.

## Licence

Copyright (C) 2026 Jose Martinez <jose.martinez@pichinov.com>, Pichinov.

GPL v3 ou ultérieure (voir `COPYING`).
