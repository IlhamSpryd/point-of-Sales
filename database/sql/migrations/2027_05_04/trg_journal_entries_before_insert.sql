BEGIN
                DECLARE period_status VARCHAR(20);
                SELECT status INTO period_status FROM accounting_periods WHERE id = NEW.accounting_period_id;
                IF period_status = 'LOCKED' OR (period_status = 'CLOSED' AND NEW.journal_type <> 'CLOSING_ENTRY') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIN-M7-08: Posting jurnal ke periode akuntansi CLOSED atau LOCKED ditolak.';
                END IF;
            END
