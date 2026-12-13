BEGIN
                DECLARE parent_status VARCHAR(30);
                SELECT status INTO parent_status FROM journal_entries WHERE id = OLD.journal_entry_id;
                IF parent_status IN ('POSTED', 'REVERSED') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIN-M7-08: Baris jurnal yang sudah POSTED tidak dapat dihapus.';
                END IF;
            END
