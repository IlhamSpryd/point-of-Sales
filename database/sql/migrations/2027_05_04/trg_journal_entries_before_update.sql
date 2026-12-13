BEGIN
                            IF OLD.status IN ('POSTED', 'REVERSED') THEN
                                IF OLD.status = 'POSTED' AND NEW.status = 'REVERSED' THEN
                                    IF OLD.total_debit <> NEW.total_debit
                                       OR OLD.total_credit <> NEW.total_credit
                                       OR OLD.posting_date <> NEW.posting_date
                                       OR OLD.accounting_period_id <> NEW.accounting_period_id
                                       OR OLD.tenant_id <> NEW.tenant_id
                                       OR OLD.journal_number <> NEW.journal_number THEN
                                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIN-M7-08: Modifikasi nilai finansial jurnal POSTED dilarang saat reversal.';
                                    END IF;
                                ELSE
                                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIN-M7-08: Modifikasi jurnal POSTED/REVERSED dilarang. Gunakan jurnal pembalik (reversal).';
                                END IF;
                            END IF;
                        END
