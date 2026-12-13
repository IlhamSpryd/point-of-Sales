BEGIN
                    DECLARE v_order_status VARCHAR(50);

                    -- 1. Identitas permanen tidak boleh diubah
                    IF (NEW.id <=> OLD.id = 0)
                        OR (NEW.order_id <=> OLD.order_id = 0)
                        OR (NEW.tenant_id <=> OLD.tenant_id = 0)
                        OR (NEW.store_id <=> OLD.store_id = 0)
                        OR (NEW.created_at <=> OLD.created_at = 0)
                    THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items: id, order_id, tenant_id, store_id, created_at tidak dapat diubah (UPDATE dilarang).';
                    END IF;

                    -- 2. Cek status order induk
                    SELECT order_status INTO v_order_status
                    FROM orders
                    WHERE id = OLD.order_id;

                    IF v_order_status <=> 'pending' THEN
                        -- Pesanan masih pending: izinkan perubahan kuantitas, harga, diskon baris, opsi, notes, dll.
                        BEGIN END;
                    ELSE
                        -- Pesanan non-pending (paid, void, cancelled, expired, failed):
                        -- Hanya status pemrosesan/persiapan dan processed_by yang boleh berubah
                        IF (NEW.product_id <=> OLD.product_id = 0)
                            OR (NEW.qty <=> OLD.qty = 0)
                            OR (NEW.order_price <=> OLD.order_price = 0)
                            OR (NEW.order_subtotal <=> OLD.order_subtotal = 0)
                            OR (NEW.options <=> OLD.options = 0)
                            OR (NEW.notes <=> OLD.notes = 0)
                            OR (NEW.item_discount_amount <=> OLD.item_discount_amount = 0)
                            OR (NEW.net_line_total <=> OLD.net_line_total = 0)
                        THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items: pesanan non-pending bersifat imutabel, hanya preparation_status dan processed_by yang boleh berubah (UPDATE dilarang).';
                        END IF;
                    END IF;
                END
