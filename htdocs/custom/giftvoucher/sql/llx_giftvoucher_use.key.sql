-- Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
-- GPL v3+
ALTER TABLE llx_giftvoucher_use ADD INDEX idx_giftvoucher_use_voucher (fk_giftvoucher);
ALTER TABLE llx_giftvoucher_use ADD INDEX idx_giftvoucher_use_facture (fk_facture);
