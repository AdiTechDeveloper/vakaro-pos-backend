-- =====================================================================
-- BULK SALES IMPORT (Excel -> CSV -> database)
--
-- STEP 1  Run this whole file once. It creates the staging table and
--         two procedures. It does not touch any existing data.
-- STEP 2  Load the CSV into `sales_import_rows`   (see bottom of file).
-- STEP 3  CALL sales_import_run(<user id>);
-- STEP 4  Check errors, fix them, load again, call again.
--
-- Each bill is saved in its own transaction, with the same calculations
-- as SalesBillController::store() + pay(). A bill with any error is
-- skipped completely. A bill that is already saved is never saved twice.
-- =====================================================================

-- All data columns are text on purpose: the procedure checks them, so a
-- wrong value gives a clear message instead of a failed upload.
CREATE TABLE IF NOT EXISTS sales_import_rows (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  branch_name     VARCHAR(150) NULL,
  bill_no         VARCHAR(100) NULL,
  bill_date       VARCHAR(30)  NULL,
  customer_name   VARCHAR(255) NULL,
  customer_mobile VARCHAR(30)  NULL,
  product         VARCHAR(255) NULL,
  qty             VARCHAR(30)  NULL,
  selling_price   VARCHAR(30)  NULL,
  cash_amount     VARCHAR(30)  NULL,
  online_amount   VARCHAR(30)  NULL,
  status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
  message         VARCHAR(255) NULL,
  sales_bill_id   BIGINT UNSIGNED NULL,
  KEY sir_bill_idx (branch_name, bill_no),
  KEY sir_status_idx (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS sales_import_one_bill;
DROP PROCEDURE IF EXISTS sales_import_run;

DELIMITER $$

CREATE PROCEDURE sales_import_one_bill(
  IN p_user_id  BIGINT UNSIGNED,
  IN p_store_id BIGINT UNSIGNED,
  IN p_branch   VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  IN p_ref      VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
)
bill: BEGIN
  DECLARE v_err       TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_key       VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_date_txt  VARCHAR(30)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_mobile    VARCHAR(30)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_cust_name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_product   VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_bill_no   VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_schedule  VARCHAR(10)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_qty_txt, v_price_txt, v_cash_txt, v_online_txt
                      VARCHAR(30)  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_day DATE;
  DECLARE v_at DATETIME;
  DECLARE v_n, v_dates, v_mobiles, v_cashes, v_onlines, v_seq INT DEFAULT 0;
  DECLARE v_same_state, v_inclusive, v_loose, v_rx, v_last, v_over TINYINT DEFAULT 0;
  DECLARE v_branch_id, v_bill_id, v_line_id, v_row, v_customer_id,
          v_product_id, v_gst_id, v_inv_id, v_dummy BIGINT UNSIGNED;
  DECLARE v_qty, v_left, v_avail, v_take DECIMAL(15,3);
  DECLARE v_price, v_inv_price, v_mrp, v_cost DECIMAL(16,6);
  DECLARE v_rate DECIMAL(5,2);
  DECLARE v_raw_cogs DECIMAL(30,9);
  -- line totals (l), what is still to be given to a batch (r), one batch (a)
  DECLARE l_taxable, l_gst, l_amount, l_cgst, l_sgst, l_igst DECIMAL(15,2);
  DECLARE r_taxable, r_gst, r_amount, r_cgst, r_sgst, r_igst DECIMAL(15,2);
  DECLARE a_taxable, a_gst, a_amount, a_cgst, a_sgst, a_igst, a_cogs, l_cogs DECIMAL(15,2);
  DECLARE t_amount, t_gst, t_cogs, t_profit, t_saved DECIMAL(15,2) DEFAULT 0;
  DECLARE v_cash_in, v_cash, v_online, v_paid, v_points, v_balance DECIMAL(15,2) DEFAULT 0;

  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    GET DIAGNOSTICS CONDITION 1 v_err = MESSAGE_TEXT;
    ROLLBACK;
    UPDATE sales_import_rows
       SET status = 'error', message = LEFT(v_err, 255)
     WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending';
  END;

  START TRANSACTION;

  -- Same lock as the billing screen, so bill numbers never clash with live billing
  SELECT id INTO v_dummy FROM stores WHERE id = p_store_id FOR UPDATE;

  -- ---------- Branch ----------
  SELECT COUNT(*), MIN(b.id), MAX(BINARY COALESCE(s.state,'') = BINARY COALESCE(b.state,''))
    INTO v_n, v_branch_id, v_same_state
    FROM branches b JOIN stores s ON s.id = b.store_id
   WHERE b.store_id = p_store_id AND b.name = p_branch;
  IF v_n <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Branch not found (or two branches have this name)';
  END IF;

  -- ---------- Already saved? ----------
  SET v_key = CONCAT('excel-sale:', p_store_id, ':', v_branch_id, ':', p_ref);
  SELECT MAX(id) INTO v_bill_id FROM sales_bills WHERE last_idempotency_key_store = v_key;
  IF v_bill_id IS NOT NULL THEN
    UPDATE sales_import_rows
       SET status = 'already_saved', message = NULL, sales_bill_id = v_bill_id
     WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending';
    COMMIT;
    LEAVE bill;
  END IF;

  -- ---------- Bill level values ----------
  SELECT COUNT(DISTINCT NULLIF(bill_date,'')),     MAX(NULLIF(bill_date,'')),
         COUNT(DISTINCT NULLIF(customer_mobile,'')), MAX(NULLIF(customer_mobile,'')),
         MAX(NULLIF(customer_name,'')),
         COUNT(DISTINCT NULLIF(cash_amount,'')),   MAX(NULLIF(REPLACE(cash_amount,',',''),'')),
         COUNT(DISTINCT NULLIF(online_amount,'')), MAX(NULLIF(REPLACE(online_amount,',',''),''))
    INTO v_dates, v_date_txt, v_mobiles, v_mobile, v_cust_name,
         v_cashes, v_cash_txt, v_onlines, v_online_txt
    FROM sales_import_rows
   WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending';

  IF v_dates > 1 OR v_mobiles > 1 OR v_cashes > 1 OR v_onlines > 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rows of one bill have different date, mobile, cash or online amount';
  END IF;

  SET v_date_txt = REPLACE(v_date_txt, '/', '-');
  IF v_date_txt REGEXP '^[0-9]{4}-[0-9]{1,2}-[0-9]{1,2}$' THEN
    SET v_day = STR_TO_DATE(v_date_txt, '%Y-%m-%d');
  ELSEIF v_date_txt REGEXP '^[0-9]{1,2}-[0-9]{1,2}-[0-9]{4}$' THEN
    SET v_day = STR_TO_DATE(v_date_txt, '%d-%m-%Y');
  END IF;
  IF v_day IS NULL OR v_day < '2000-01-01' OR v_day > CURDATE() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bill date is wrong or in the future (use YYYY-MM-DD)';
  END IF;
  SET v_at = TIMESTAMP(v_day, CURTIME());

  IF v_mobile IS NULL OR v_mobile NOT REGEXP '^[+]?[0-9]{6,14}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer mobile is missing or wrong';
  END IF;

  IF COALESCE(v_cash_txt,'0')   NOT REGEXP '^[0-9]{1,10}([.][0-9]+)?$'
  OR COALESCE(v_online_txt,'0') NOT REGEXP '^[0-9]{1,10}([.][0-9]+)?$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cash or online amount is not a number';
  END IF;
  SET v_cash_in = ROUND(CAST(COALESCE(v_cash_txt,'0')   AS DECIMAL(20,6)), 2);
  SET v_online  = ROUND(CAST(COALESCE(v_online_txt,'0') AS DECIMAL(20,6)), 2);

  -- ---------- Customer (create only if the mobile is new) ----------
  SELECT MAX(id) INTO v_customer_id FROM customers WHERE store_id = p_store_id AND mobile = v_mobile;
  IF v_customer_id IS NULL THEN
    INSERT INTO customers (store_id, branch_id, name, mobile, created_at, updated_at)
    VALUES (p_store_id, v_branch_id, COALESCE(v_cust_name,'Walk-in Customer'), v_mobile, NOW(), NOW());
    SET v_customer_id = LAST_INSERT_ID();
  END IF;

  -- ---------- Bill number, same format as the billing screen ----------
  SELECT COUNT(*) + 1 INTO v_seq FROM sales_bills
   WHERE store_id = p_store_id AND branch_id = v_branch_id
     AND created_at >= v_day AND created_at < v_day + INTERVAL 1 DAY;
  REPEAT
    SET v_bill_no = CONCAT(
      LPAD(p_store_id,  GREATEST(2, LENGTH(p_store_id)),  '0'),
      LPAD(v_branch_id, GREATEST(2, LENGTH(v_branch_id)), '0'),
      LPAD(p_user_id,   GREATEST(2, LENGTH(p_user_id)),   '0'),
      DATE_FORMAT(v_day, '%y%m%d'),
      LPAD(v_seq, GREATEST(4, LENGTH(v_seq)), '0'));
    SELECT COUNT(*) INTO v_n FROM sales_bills WHERE bill_no = v_bill_no;
    SET v_seq = v_seq + 1;
  UNTIL v_n = 0 END REPEAT;

  INSERT INTO sales_bills (store_id, branch_id, user_id, customer_id, bill_no, created_by,
                           last_idempotency_key_store, created_at, updated_at)
  VALUES (p_store_id, v_branch_id, p_user_id, v_customer_id, v_bill_no, p_user_id,
          v_key, v_at, NOW());
  SET v_bill_id = LAST_INSERT_ID();

  -- ---------- Products of the bill ----------
  SELECT MIN(id) INTO v_row FROM sales_import_rows
   WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending';

  WHILE v_row IS NOT NULL DO
    SELECT product, REPLACE(COALESCE(qty,''),',',''), REPLACE(COALESCE(selling_price,''),',','')
      INTO v_product, v_qty_txt, v_price_txt
      FROM sales_import_rows WHERE id = v_row;

    -- barcode first, then SKU, then exact name
    SET v_product_id = NULL;
    SELECT MAX(id) INTO v_product_id FROM products
     WHERE store_id = p_store_id AND deleted_at IS NULL AND barcode = v_product;
    IF v_product_id IS NULL THEN
      SELECT MAX(id) INTO v_product_id FROM products
       WHERE store_id = p_store_id AND deleted_at IS NULL AND sku = v_product;
    END IF;
    IF v_product_id IS NULL THEN
      SELECT COUNT(*), MAX(id) INTO v_n, v_product_id FROM products
       WHERE store_id = p_store_id AND deleted_at IS NULL AND name = v_product;
      IF v_n > 1 THEN
        SET v_err = LEFT(CONCAT('Two products have this name, use barcode: ', v_product), 128);
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
      END IF;
    END IF;
    IF v_product_id IS NULL THEN
      SET v_err = LEFT(CONCAT('Product not found: ', COALESCE(v_product,'(blank)')), 128);
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
    END IF;

    IF v_qty_txt NOT REGEXP '^[0-9]{1,8}([.][0-9]+)?$' OR v_price_txt NOT REGEXP '^[0-9]{1,8}([.][0-9]+)?$' THEN
      SET v_err = LEFT(CONCAT('Qty or selling price is not a number: ', v_product), 128);
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
    END IF;
    SET v_qty   = ROUND(CAST(v_qty_txt   AS DECIMAL(20,6)), 3);
    SET v_price = CAST(v_price_txt AS DECIMAL(16,6));
    IF v_qty < 0.01 OR v_price <= 0 THEN
      SET v_err = LEFT(CONCAT('Qty and selling price must be more than 0: ', v_product), 128);
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
    END IF;

    SELECT p.gst_inclusive, p.gst_rate_id, COALESCE(g.rate,0), p.allow_loose,
           p.requires_prescription, p.drug_schedule
      INTO v_inclusive, v_gst_id, v_rate, v_loose, v_rx, v_schedule
      FROM products p LEFT JOIN gst_rates g ON g.id = p.gst_rate_id
     WHERE p.id = v_product_id;
    IF v_loose = 1 OR v_rx = 1 OR v_schedule IN ('H','H1','X') THEN
      SET v_err = LEFT(CONCAT('Loose or prescription medicine, bill it from the screen: ', v_product), 128);
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
    END IF;

    -- GST of the full line
    IF v_rate > 0 AND v_inclusive = 1 THEN
      SET l_amount  = ROUND(v_price * v_qty, 2);
      SET l_taxable = ROUND(v_price * v_qty * 100 / (100 + v_rate), 2);
      SET l_gst     = ROUND(v_price * v_qty * v_rate / (100 + v_rate), 2);
    ELSE
      SET l_taxable = ROUND(v_price * v_qty, 2);
      SET l_gst     = ROUND(v_price * v_qty * v_rate / 100, 2);
      SET l_amount  = l_taxable + l_gst;
    END IF;
    IF v_same_state = 1 THEN
      SET l_cgst = ROUND(l_gst / 2, 2), l_sgst = l_gst - ROUND(l_gst / 2, 2), l_igst = 0;
    ELSE
      SET l_cgst = 0, l_sgst = 0, l_igst = l_gst;
    END IF;
    SET r_taxable = l_taxable, r_gst = l_gst, r_amount = l_amount,
        r_cgst = l_cgst, r_sgst = l_sgst, r_igst = l_igst;
    SET v_left = v_qty, v_raw_cogs = 0, l_cogs = 0;

    -- Take stock: batch with the same price first, then earliest expiry
    WHILE v_left > 0 DO
      SET v_inv_id = NULL;
      SELECT id, qty - sold_qty - COALESCE(expired_qty,0), selling_price, mrp, cost_price, units_per_pack > 1
        INTO v_inv_id, v_avail, v_inv_price, v_mrp, v_cost, v_loose
        FROM inventories
       WHERE product_id = v_product_id AND branch_id = v_branch_id AND deleted_at IS NULL
         AND qty - sold_qty - COALESCE(expired_qty,0) > 0
         AND (expiry_date IS NULL OR expiry_date >= v_day)
       ORDER BY ABS(selling_price - v_price) < 0.005 DESC, expiry_date IS NULL, expiry_date, id
       LIMIT 1 FOR UPDATE;

      IF v_inv_id IS NULL THEN
        SET v_err = LEFT(CONCAT('Not enough stock (short by ', v_left, '): ', v_product), 128);
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
      END IF;
      IF v_loose = 1 THEN
        SET v_err = LEFT(CONCAT('Stock is kept in loose units, bill it from the screen: ', v_product), 128);
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
      END IF;

      SET v_take = LEAST(v_avail, v_left);
      SET v_last = (v_take = v_left);
      SET v_over = (ABS(v_inv_price - v_price) >= 0.005);
      UPDATE inventories SET sold_qty = sold_qty + v_take, updated_at = NOW() WHERE id = v_inv_id;

      SET v_raw_cogs = v_raw_cogs + v_cost * v_take;
      IF v_last THEN
        SET a_taxable = r_taxable, a_gst = r_gst, a_amount = r_amount,
            a_cgst = r_cgst, a_sgst = r_sgst, a_igst = r_igst,
            a_cogs = ROUND(v_raw_cogs, 2) - l_cogs;
      ELSE
        SET a_taxable = LEAST(r_taxable, ROUND(l_taxable * v_take / v_qty, 2)),
            a_gst     = LEAST(r_gst,     ROUND(l_gst     * v_take / v_qty, 2)),
            a_amount  = LEAST(r_amount,  ROUND(l_amount  * v_take / v_qty, 2)),
            a_cgst    = LEAST(r_cgst,    ROUND(l_cgst    * v_take / v_qty, 2)),
            a_sgst    = LEAST(r_sgst,    ROUND(l_sgst    * v_take / v_qty, 2)),
            a_igst    = LEAST(r_igst,    ROUND(l_igst    * v_take / v_qty, 2)),
            a_cogs    = ROUND(v_cost * v_take, 2);
      END IF;

      INSERT INTO sales_bill_lines
        (sales_bill_id, product_id, branch_id, inventory_id, qty, sale_unit, units_per_pack,
         rate, selling_price, original_price, override_price, is_price_overridden,
         taxable_amount, amount, cgst, sgst, igst, total_gst, cogs, profit, created_at, updated_at)
      VALUES
        (v_bill_id, v_product_id, v_branch_id, v_inv_id, v_take, 'pack', 1,
         v_price, v_price, v_inv_price, IF(v_over, v_price, NULL), v_over,
         a_taxable, a_amount, a_cgst, a_sgst, a_igst, a_gst, a_cogs, a_taxable - a_cogs, v_at, NOW());
      SET v_line_id = LAST_INSERT_ID();

      IF v_over THEN
        INSERT INTO price_overrides
          (sale_bill_id, sale_bill_line_id, product_id, branch_id, original_price, override_price,
           difference, qty, total_loss, overridden_by, created_at, updated_at)
        VALUES
          (v_bill_id, v_line_id, v_product_id, v_branch_id, v_inv_price, v_price,
           ROUND(v_inv_price - v_price, 2), v_take, ROUND((v_inv_price - v_price) * v_take, 2),
           p_user_id, v_at, NOW());
      END IF;

      IF a_gst > 0 THEN
        INSERT INTO gst_output_ledgers
          (sales_bill_id, sales_bill_line_id, product_id, gst_rate_id, cgst, sgst, igst, total_gst, created_at, updated_at)
        VALUES
          (v_bill_id, v_line_id, v_product_id, v_gst_id, a_cgst, a_sgst, a_igst, a_gst, v_at, NOW());
      END IF;

      SET r_taxable = r_taxable - a_taxable, r_gst = r_gst - a_gst, r_amount = r_amount - a_amount,
          r_cgst = r_cgst - a_cgst, r_sgst = r_sgst - a_sgst, r_igst = r_igst - a_igst,
          l_cogs = l_cogs + a_cogs, v_left = v_left - v_take,
          t_saved = t_saved + ROUND((v_mrp - v_price) * v_take, 2);
    END WHILE;

    SET t_amount = t_amount + l_amount, t_gst = t_gst + l_gst,
        t_cogs = t_cogs + l_cogs, t_profit = t_profit + l_taxable - l_cogs;

    SELECT MIN(id) INTO v_row FROM sales_import_rows
     WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending' AND id > v_row;
  END WHILE;

  -- ---------- Payment ----------
  IF v_online > t_amount THEN
    SET v_err = CONCAT('Online amount is more than the bill total ', t_amount);
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_err;
  END IF;
  SET v_cash = LEAST(v_cash_in, t_amount - v_online);
  SET v_paid = v_cash + v_online;

  IF v_cash > 0 THEN
    INSERT INTO sales_bill_payments (sales_bill_id, method, amount, status, created_at, updated_at)
    VALUES (v_bill_id, 'cash', v_cash, 'success', v_at, NOW());
  END IF;
  IF v_online > 0 THEN
    INSERT INTO sales_bill_payments (sales_bill_id, method, amount, status, created_at, updated_at)
    VALUES (v_bill_id, 'online', v_online, 'success', v_at, NOW());
  END IF;

  -- ---------- Loyalty points: 1% of the bill ----------
  SET v_points = ROUND(t_amount * 0.01, 2);
  IF v_points > 0 THEN
    SELECT loyalty_points INTO v_balance FROM customers WHERE id = v_customer_id FOR UPDATE;
    UPDATE customers SET loyalty_points = v_balance + v_points, updated_at = NOW() WHERE id = v_customer_id;
    INSERT INTO customer_loyalty_transactions
      (customer_id, sales_bill_id, type, points, balance_before, balance_after, note, created_by, created_at, updated_at)
    VALUES
      (v_customer_id, v_bill_id, 'earned', v_points, v_balance, v_balance + v_points,
       CONCAT('Earned on bill ', v_bill_no, ' (1% of net payable amount)'), p_user_id, NOW(), NOW());
  END IF;

  UPDATE sales_bills
     SET subtotal = t_amount, total_amount = t_amount, total_gst = t_gst,
         total_saved = t_saved, total_cogs = t_cogs, total_profit = t_profit,
         cash_received = IF(v_cash_in + v_online = 0, NULL, v_cash_in), online_received = v_online,
         balance_return = IF(v_cash_in > 0, v_cash_in - v_cash, NULL),
         paid_amount = v_paid, due_amount = t_amount - v_paid,
         payment_status = CASE WHEN v_paid = t_amount THEN 'paid' WHEN v_paid > 0 THEN 'partial' ELSE 'unpaid' END,
         bill_status = IF(v_paid = t_amount, 'completed', 'pending'),
         points_earned = v_points
   WHERE id = v_bill_id;

  UPDATE sales_import_rows
     SET status = 'saved', message = v_bill_no, sales_bill_id = v_bill_id
   WHERE branch_name = p_branch AND bill_no = p_ref AND status = 'pending';
  COMMIT;
END$$

CREATE PROCEDURE sales_import_run(IN p_user_id BIGINT UNSIGNED)
BEGIN
  DECLARE v_store_id, v_first BIGINT UNSIGNED;
  DECLARE v_n INT DEFAULT 0;
  DECLARE v_branch VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  DECLARE v_ref    VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

  SELECT MAX(store_id) INTO v_store_id FROM users WHERE id = p_user_id AND deleted_at IS NULL;
  IF v_store_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'User id not found, or the user has no store';
  END IF;

  -- Accounting entries are made by Laravel code, SQL cannot make them
  SELECT COUNT(*) INTO v_n FROM ledger_settings
   WHERE store_id = v_store_id AND opening_posted_at IS NOT NULL;
  IF v_n > 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting ledger is active for this store, SQL import would miss its entries';
  END IF;

  -- Clean the text, and drop empty Excel rows
  UPDATE sales_import_rows
     SET branch_name = TRIM(branch_name), bill_no = TRIM(bill_no), bill_date = TRIM(bill_date),
         customer_name = TRIM(customer_name), customer_mobile = REPLACE(TRIM(customer_mobile),' ',''),
         product = TRIM(product), qty = TRIM(qty), selling_price = TRIM(selling_price),
         cash_amount = TRIM(cash_amount), online_amount = TRIM(REPLACE(online_amount, '\r', ''))
   WHERE status = 'pending';
  DELETE FROM sales_import_rows
   WHERE status = 'pending' AND COALESCE(bill_no,'') = '' AND COALESCE(product,'') = '';
  UPDATE sales_import_rows SET status = 'error', message = 'Branch name or bill no is blank'
   WHERE status = 'pending' AND (COALESCE(bill_no,'') = '' OR COALESCE(branch_name,'') = '');

  SELECT MIN(id) INTO v_first FROM sales_import_rows WHERE status = 'pending';
  WHILE v_first IS NOT NULL DO
    SELECT branch_name, bill_no INTO v_branch, v_ref FROM sales_import_rows WHERE id = v_first;
    CALL sales_import_one_bill(p_user_id, v_store_id, v_branch, v_ref);
    SELECT MIN(id) INTO v_first FROM sales_import_rows WHERE status = 'pending' AND id > v_first;
  END WHILE;

  SELECT status, COUNT(DISTINCT branch_name, bill_no) AS bills, COUNT(*) AS excel_rows
    FROM sales_import_rows GROUP BY status;
END$$

DELIMITER ;

-- =====================================================================
-- RUN THESE BY HAND (they are comments, so STEP 1 does not run them)
-- =====================================================================
--
-- Take a full database backup first (click the database name, then Export).
--
-- STEP 2: empty the staging table, then load the CSV with (a) or (b).
--   Columns: see sales_import_sample_1.csv
--
--   TRUNCATE TABLE sales_import_rows;
--
-- (a) On hosting: phpMyAdmin > table sales_import_rows > Import
--     Format: CSV, skip 1 line from the start, separated by , enclosed by "
--     Column names: branch_name,bill_no,bill_date,customer_name,customer_mobile,product,qty,selling_price,cash_amount,online_amount
--
-- (b) On your own computer:
--
--   LOAD DATA LOCAL INFILE 'D:/sales.csv'
--   INTO TABLE sales_import_rows
--   CHARACTER SET utf8mb4
--   FIELDS TERMINATED BY ',' OPTIONALLY ENCLOSED BY '"' ESCAPED BY ''
--   LINES TERMINATED BY '\r\n'
--   IGNORE 1 LINES
--   (branch_name, bill_no, bill_date, customer_name, customer_mobile,
--    product, qty, selling_price, cash_amount, online_amount);
--
-- Check the count: it must equal the number of data rows in the Excel.
-- (0 or too few rows: the CSV was not saved by Excel on Windows, use '\n' above.)
--   SELECT COUNT(*) FROM sales_import_rows;
--
-- Then run sales_import_check.sql. No rows = ready (only if the count above is right).
--
-- STEP 3:
--   CALL sales_import_run(3);        -- 3 = id from the users table
--
-- STEP 4:
--   SELECT branch_name, bill_no, product, message
--   FROM sales_import_rows WHERE status = 'error';
--
-- STEP 5, all imported bills (Excel bill no is the last part of the key):
--   SELECT bill_no, last_idempotency_key_store, total_amount, payment_status, created_at
--   FROM sales_bills WHERE last_idempotency_key_store LIKE 'excel-sale:%' ORDER BY id DESC;
--
-- Do not commit real sales CSV files to git, they hold customer names and mobiles.
