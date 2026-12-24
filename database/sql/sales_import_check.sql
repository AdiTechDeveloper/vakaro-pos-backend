-- Read-only check, run AFTER loading the data and BEFORE sales_import_run().
-- Every row it returns is a problem to look at. No rows = ready to import.
SELECT x.branch_name, x.product, x.sale_qty, x.stock_qty,
       CASE
         WHEN x.branch_id IS NULL     THEN 'Branch name not found'
         WHEN x.product_id IS NULL    THEN 'Product not found'
         WHEN x.stock_qty < x.sale_qty THEN 'Not enough stock'
         ELSE 'GST is added on top of the price, bill total will be higher'
       END AS problem
FROM (
  SELECT q.*, p.gst_inclusive, p.gst_rate_id,
         (SELECT COALESCE(SUM(i.qty - i.sold_qty - COALESCE(i.expired_qty,0)),0)
            FROM inventories i
           WHERE i.product_id = q.product_id AND i.branch_id = q.branch_id AND i.deleted_at IS NULL
             AND i.qty - i.sold_qty - COALESCE(i.expired_qty,0) > 0
             AND (i.expiry_date IS NULL OR i.expiry_date >= q.last_day)) AS stock_qty
  FROM (
    SELECT r.branch_name, r.product, b.id AS branch_id,
           SUM(CAST(REPLACE(r.qty,',','') AS DECIMAL(15,3))) AS sale_qty,
           MAX(r.bill_date) AS last_day,
           COALESCE(
             (SELECT MAX(p1.id) FROM products p1 WHERE p1.store_id = b.store_id AND p1.deleted_at IS NULL AND p1.barcode = r.product),
             (SELECT MAX(p2.id) FROM products p2 WHERE p2.store_id = b.store_id AND p2.deleted_at IS NULL AND p2.sku = r.product),
             (SELECT MAX(p3.id) FROM products p3 WHERE p3.store_id = b.store_id AND p3.deleted_at IS NULL AND p3.name = r.product)
           ) AS product_id
      FROM sales_import_rows r
      LEFT JOIN branches b ON b.name = r.branch_name
     WHERE r.status = 'pending'
     GROUP BY r.branch_name, r.product, b.id, b.store_id
  ) q
  LEFT JOIN products p ON p.id = q.product_id
) x
WHERE x.branch_id IS NULL OR x.product_id IS NULL OR x.stock_qty < x.sale_qty
   OR (x.gst_inclusive = 0 AND x.gst_rate_id IS NOT NULL);
