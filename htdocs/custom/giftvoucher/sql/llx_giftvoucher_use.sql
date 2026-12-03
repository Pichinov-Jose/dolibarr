-- Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
-- GPL v3+
-- Historique des bons : chaque utilisation (montant, vente, règlement, vendeur, dérogation titulaire),
-- et les changements d'état (annulation, réactivation).
CREATE TABLE llx_giftvoucher_use (
  rowid integer AUTO_INCREMENT PRIMARY KEY,
  entity integer DEFAULT 1 NOT NULL,
  fk_giftvoucher integer NOT NULL,
  date_use datetime NOT NULL,
  amount double(24,8) DEFAULT 0 NOT NULL,
  remaining_after double(24,8) NULL,
  fk_facture integer NULL,
  fk_paiement integer NULL,
  fk_soc integer NULL,
  fk_user integer NULL,
  holder_override smallint DEFAULT 0 NOT NULL,
  note varchar(255) NULL,
  import_key varchar(14) NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
