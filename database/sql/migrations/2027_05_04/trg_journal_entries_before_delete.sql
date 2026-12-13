BEGIN
                IF OLD.status IN ('POSTED', 'REVERSED') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIN-M7-08: Penghapusan jurnal POSTED/REVERSED dilarang keras.';
                END IF;
            END
