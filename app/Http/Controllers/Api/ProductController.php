<?php

namespace App\Http\Controllers\Api;

use App\Exports\ProductDetailsTemplateExport;
use App\Exports\ProductTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\PharmacyProductFields;
use App\Imports\ProductRowsImport;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\FeatureService;
use App\Support\ProductDetailsColumns;
use App\Support\StockLabel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Milon\Barcode\Facades\DNS1DFacade as DNS1D;

class ProductController extends Controller
{
    // GET /api/products/all  (paginated: ?page=&per_page=&search=&category_id=&brand_id=&in_stock=1&with_inventories=1&branch_id=)
    public function getAllProducts(Request $request)
    {
        $user = Auth::user();
        $role = $user->role;
        $storeId = $user->store_id;

        $branchId = null;

        if ($role === 'manager') {
            $branchId = $user->branch_id
                ?: DB::table('branch_staff')->where('user_id', $user->id)->value('branch_id');

            if (! $branchId) {
                return response()->json([
                    'status' => true,
                    'products' => [],
                    'meta' => ['page' => 1, 'per_page' => 0, 'total' => 0, 'last_page' => 1],
                ], 200);
            }
        } elseif ($role === 'admin' && $request->filled('branch_id')) {
            $branchId = (int) $request->branch_id;
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 500);
        $today = now()->toDateString();

        // Sellable stock rows (not sold out, not expired) -- ek hi jagah define, dono jagah use hota hai
        $sellable = function ($q) use ($today, $branchId) {
            $q->whereNull('inventories.deleted_at')
                ->whereColumn('inventories.sold_qty', '<', 'inventories.qty')
                ->where(function ($q2) use ($today) {
                    $q2->whereNull('inventories.expiry_date')
                        ->orWhere('inventories.expiry_date', '>=', $today);
                })
                ->when($branchId, fn ($q3) => $q3->where('inventories.branch_id', $branchId));
        };

        $query = Product::query()
            ->select('products.*')
            ->where('products.store_id', $storeId)
            ->with(['brand:id,name', 'category:id,name', 'gstRate'])
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.trim($request->search).'%';
                $q->where(function ($q2) use ($term) {
                    $q2->where('products.name', 'like', $term)
                        ->orWhere('products.sku', 'like', $term)
                        ->orWhere('products.barcode', 'like', $term);
                });
            })
            ->when($request->filled('category_id'), fn ($q) => $q->where('products.category_id', $request->category_id))
            ->when($request->filled('brand_id'), fn ($q) => $q->where('products.brand_id', $request->brand_id))
            // sirf stock wale products (?in_stock=1)
            ->when($request->boolean('in_stock'), function ($q) use ($sellable) {
                $q->whereExists(function ($sub) use ($sellable) {
                    $sub->select(DB::raw(1))
                        ->from('inventories')
                        ->whereColumn('inventories.product_id', 'products.id');
                    $sellable($sub);
                });
            })
            ->addSelect([
                'total_stock' => Inventory::selectRaw('COALESCE(SUM(qty - sold_qty), 0)')
                    ->whereColumn('inventories.product_id', 'products.id')
                    ->where($sellable),
            ])
            ->orderBy('products.name');

        // Inventories bhaari hoti hain: sirf ?with_inventories=1 par, aur sirf is page ke products ki
        if ($request->boolean('with_inventories')) {
            $query->with(['inventories' => function ($q) use ($sellable) {
                $q->where($sellable);
            }]);
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'status' => true,
            'products' => $page->items(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ], 200);
    }

    // GET /api/products  (POS list: ?page=&per_page=&search=&category_id=&brand_id=&branch_id=&show_out_of_stock=1)
  public function index(Request $request)
    {
        $user = Auth::user();
        $storeId = $user->store_id;

        if ($user->role === 'admin') {
            $storeBranchIds = Branch::where('store_id', $storeId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->toArray();

            if ($request->filled('branch_id')) {
                $requested = (int) $request->branch_id;
                $branchIds = in_array($requested, $storeBranchIds, true) ? [$requested] : [];
            } else {
                $branchIds = $storeBranchIds;
            }
        } else {
            $branchIds = $user->branches->pluck('id')->toArray();
        }

        $showOutOfStock = $request->boolean('show_out_of_stock', false);
        $today = now()->toDateString();

        // Bikne layak stock row (khatam nahi, expire nahi) -- ek hi jagah define
        $sellable = function ($q) use ($branchIds, $today) {
            $q->whereNull('inventories.deleted_at')
                ->whereIn('inventories.branch_id', $branchIds)
                ->whereRaw('(inventories.qty - inventories.sold_qty - COALESCE(inventories.expired_qty, 0)) > 0')
                ->where(function ($q2) use ($today) {
                    $q2->whereNull('inventories.expiry_date')
                        ->orWhere('inventories.expiry_date', '>=', $today);
                });
        };

        $query = Product::query()
            ->where('products.store_id', $storeId)
            ->when($request->filled('category_id'), fn ($q) => $q->where('products.category_id', $request->category_id))
            ->when($request->filled('brand_id'), fn ($q) => $q->where('products.brand_id', $request->brand_id))
            ->when($request->filled('search'), function ($q) use ($request) {
                $raw = trim($request->search);
                $term = '%'.$raw.'%';
                $q->where(function ($q2) use ($term, $raw) {
                    $q2->where('products.name', 'like', $term)
                        ->orWhere('products.salt_composition', 'like', $term)
                        ->orWhere('products.manufacturer', 'like', $term)
                        // scanner: exact SKU / barcode / batch barcode
                        ->orWhere('products.sku', $raw)
                        ->orWhere('products.barcode', $raw)
                        ->orWhereIn('products.id', function ($sub) use ($raw) {
                            $sub->select('inventories.product_id')->from('inventories')
                                ->where('inventories.batch_barcode', $raw);
                        });
                });
            })
            ->with(['store', 'brand', 'category', 'gstRate'])
            // Sirf bikne layak inventories
            ->with(['inventories' => function ($q) use ($sellable) {
                $q->where($sellable)
                    ->orderByRaw('expiry_date IS NULL, expiry_date ASC')
                    ->orderBy('id', 'asc');
            }])
            ->addSelect([
                'total_stock' => Inventory::query()
                    ->selectRaw('COALESCE(SUM(qty - sold_qty - COALESCE(expired_qty, 0)), 0)')
                    ->whereColumn('inventories.product_id', 'products.id')
                    ->where($sellable),
                'nearest_expiry' => Inventory::query()
                    ->selectRaw('MIN(expiry_date)')
                    ->whereColumn('inventories.product_id', 'products.id')
                    ->where($sellable),
            ]);

        if (! $showOutOfStock) {
            $query->whereExists(function ($sub) use ($sellable) {
                $sub->select(DB::raw(1))->from('inventories')
                    ->whereColumn('inventories.product_id', 'products.id');
                $sellable($sub);
            })->orderByRaw('nearest_expiry IS NULL, nearest_expiry ASC')
                ->orderBy('products.name');
        } else {
            $query->orderBy('products.name');
        }
        // Same name + same expiry: id keeps the order fixed, so pages never repeat or skip a product
        $query->orderBy('products.id');

        // ?page= aaye to sirf us page ke products (POS scroll par load karta hai).
        // Bina page ke purana behaviour: poori list (sale bill, substitutes, reports).
        $paginate = $request->filled('page');
        $page = max((int) $request->input('page', 1), 1);
        $perPage = min(max((int) $request->input('per_page', 40), 1), 200);
        $hasMore = false;

        if ($paginate) {
            // One extra row tells whether another page exists, without a slow COUNT on a big table
            $products = $query->skip(($page - 1) * $perPage)->take($perPage + 1)->get();
            $hasMore = $products->count() > $perPage;
            if ($hasMore) {
                $products = $products->slice(0, $perPage)->values();
            }
        } else {
            $products = $query->get();
        }

        // last purchase bill: saare matched products ke liye, ek hi query
        $ids = $products->pluck('id');
        $lastBills = $ids->isEmpty() ? collect() : Inventory::query()
            ->join('purchase_bills', 'purchase_bills.id', '=', 'inventories.purchase_bill_id')
            ->whereIn('inventories.product_id', $ids)
            ->whereIn('inventories.branch_id', $branchIds)
            ->orderByDesc('inventories.created_at')
            ->get(['inventories.product_id', 'purchase_bills.inward_no'])
            ->unique('product_id')
            ->pluck('inward_no', 'product_id');

        $products->transform(function ($product) use ($lastBills) {
            // same batch + same selling price + same expiry = ek POS option
            $batches = $product->inventories->groupBy(
                fn ($inv) => $inv->batch_no.'|'
                    .number_format((float) $inv->selling_price, 6, '.', '').'|'
                    .($inv->expiry_date ? substr((string) $inv->expiry_date, 0, 10) : 'none')
            )->map(function ($rows) {
                $first = $rows->first();
                $upp = max(1, (int) $first->units_per_pack);

                return [
                    // Use this ID when adding the option to the cart.
                    'id' => $first->id,
                    'product_id' => $first->product_id,
                    'branch_id' => $first->branch_id,
                    'batch_no' => $first->batch_no,

                    'mrp' => (float) $first->mrp,
                    'cost_price' => (float) $first->cost_price,
                    'selling_price' => (float) $first->selling_price,
                    'units_per_pack' => $upp,
                    'pack_price' => round((float) $first->selling_price * $upp, 2),

                    'qty' => $rows->sum(fn ($i) => (float) $i->qty),
                    'sold_qty' => $rows->sum(fn ($i) => (float) $i->sold_qty),
                    'expired_qty' => $rows->sum(fn ($i) => (float) ($i->expired_qty ?? 0)),
                    'free' => $rows->sum(fn ($i) => (float) $i->free),
                    'qty_available' => $rows->sum(
                        fn ($i) => max(0, (float) $i->qty - (float) $i->sold_qty - (float) ($i->expired_qty ?? 0))
                    ),

                    'expiry_date' => $first->expiry_date,
                    'is_opening' => $first->is_opening,

                    // Preserve barcode-level details.
                    'batch_barcode' => $first->batch_barcode,
                    'inventory_ids' => $rows->pluck('id')->values(),
                    'batch_barcodes' => $rows->pluck('batch_barcode')->unique()->values(),
                ];
            })->values();

            $prices = $batches->pluck('selling_price')->filter(fn ($p) => $p !== null);

            // list ke liye bhaari text/JSON columns nahi chahiye (POS par chahiye to is line ko hata do)
            $product->makeHidden(['description', 'product_info']);
            $data = $product->toArray();

            // Use calculated sellable inventory stock instead of stale products.stock
            $stock = (float) ($product->total_stock ?? 0);
            $data['stock'] = $stock;
            $data['total_stock'] = $stock;
            $data['last_purchase_bill_no'] = $lastBills[$product->id] ?? null;

            // Card price is shown per pack (strip) for loose-enabled products
            $upp = ($product->allow_loose && (int) $product->units_per_pack >= 2)
                ? (int) $product->units_per_pack
                : 1;
            $data['min_price'] = $prices->isEmpty() ? null : round($prices->min() * $upp, 2);
            $data['max_price'] = $prices->isEmpty() ? null : round($prices->max() * $upp, 2);
            $data['has_multiple_prices'] = $prices->unique()->count() > 1;
            $data['batch_count'] = $batches->count();
            $data['batches'] = $batches;

            unset($data['inventories']);

            return $data;
        });

        $response = [
            'status' => true,
            'products' => $products,
        ];
        if ($paginate) {
            $response['meta'] = [
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $hasMore,
            ];
        }

        return response()->json($response, 200);
    }
public function matchProductsForPurchase(Request $request)
{
    $validated = $request->validate([
        'lines' => 'required|array|min:1|max:500',
        'lines.*.line_index' => 'nullable|integer|min:0',
        'lines.*.product_name' => 'nullable|string|max:255',
        'lines.*.sku' => 'nullable|string|max:100',
        'lines.*.barcode' => 'nullable|string|max:100',
        'lines.*.salt_composition' => 'nullable|string|max:500',
        'lines.*.manufacturer' => 'nullable|string|max:255',
    ]);

    $user = Auth::user();

    if (!$user || !$user->store_id) {
        return response()->json([
            'success' => false,
            'message' => 'Store not found.',
        ], 403);
    }

    $results = [];

    foreach ($validated['lines'] as $index => $line) {

        $productName = trim($line['product_name'] ?? '');
        $sku = trim($line['sku'] ?? '');
        $barcode = trim($line['barcode'] ?? '');
        $salt = trim($line['salt_composition'] ?? '');
        $manufacturer = trim($line['manufacturer'] ?? '');

        if (
            $productName === '' &&
            $sku === '' &&
            $barcode === '' &&
            $salt === '' &&
            $manufacturer === ''
        ) {
            $results[] = [
                'line_index' => $line['line_index'] ?? $index,
                'matched_product' => null,
                'candidates' => [],
            ];

            continue;
        }

        $query = Product::query()
            ->where('store_id', $user->store_id)
            ->with(['brand:id,name', 'category:id,name', 'gstRate'])
            ->where(function ($q) use (
                $productName,
                $sku,
                $barcode,
                $salt,
                $manufacturer
            ) {
                if ($sku !== '') {
                    $q->orWhere('sku', $sku);
                }

                if ($barcode !== '') {
                    $q->orWhere('barcode', $barcode);
                }

                if ($productName !== '') {
                    $q->orWhere('name', 'LIKE', '%' . $productName . '%');
                }

                if ($salt !== '') {
                    $q->orWhere('salt_composition', 'LIKE', '%' . $salt . '%');
                }

                if ($manufacturer !== '') {
                    $q->orWhere('manufacturer', 'LIKE', '%' . $manufacturer . '%');
                }
            });

        $products = $query->limit(100)->get();

        // Calculate matching score for every candidate.
        $scoredProducts = $products->map(function ($product) use (
            $productName,
            $sku,
            $barcode,
            $salt,
            $manufacturer
        ) {
            $score = 0;

            $normalize = function ($value) {
                return strtolower(
                    preg_replace('/[^a-zA-Z0-9]/', '', trim($value ?? ''))
                );
            };

            $dbName = $normalize($product->name);
            $invoiceName = $normalize($productName);

            $dbSku = $normalize($product->sku);
            $invoiceSku = $normalize($sku);

            $dbBarcode = $normalize($product->barcode);
            $invoiceBarcode = $normalize($barcode);

            $dbSalt = $normalize($product->salt_composition);
            $invoiceSalt = $normalize($salt);

            $dbManufacturer = $normalize($product->manufacturer);
            $invoiceManufacturer = $normalize($manufacturer);

            // Exact SKU match
            if ($invoiceSku !== '' && $dbSku === $invoiceSku) {
                $score += 100;
            }

            // Exact barcode match
            if ($invoiceBarcode !== '' && $dbBarcode === $invoiceBarcode) {
                $score += 100;
            }

            // Exact product name match
            if ($invoiceName !== '' && $dbName === $invoiceName) {
                $score += 80;
            } elseif (
                $invoiceName !== '' &&
                (
                    str_contains($dbName, $invoiceName) ||
                    str_contains($invoiceName, $dbName)
                )
            ) {
                $score += 50;
            }

            // Salt composition match
            if ($invoiceSalt !== '' && $dbSalt === $invoiceSalt) {
                $score += 40;
            } elseif (
                $invoiceSalt !== '' &&
                str_contains($dbSalt, $invoiceSalt)
            ) {
                $score += 20;
            }

            // Manufacturer match
            if (
                $invoiceManufacturer !== '' &&
                $dbManufacturer === $invoiceManufacturer
            ) {
                $score += 20;
            }

            return [
                'product' => $product,
                'match_score' => $score,
            ];
        })
        ->filter(function ($item) {
            return $item['match_score'] > 0;
        })
        ->sortByDesc('match_score')
        ->take(10)
        ->values();

        $candidates = $scoredProducts->map(function ($item) {
            $product = $item['product'];

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'hsn_code' => $product->hsn_code,
                'manufacturer' => $product->manufacturer,
                'salt_composition' => $product->salt_composition,
                'mrp' => $product->mrp,
                'selling_price' => $product->selling_price,
                'cost_price' => $product->cost_price,
                'gst_rate_id' => $product->gst_rate_id,
                'gst_inclusive' => $product->gst_inclusive,
                'match_score' => $item['match_score'],
            ];
        })->values();

        // Automatically select only a strong, unambiguous match.
        $matchedProduct = null;

        if ($scoredProducts->count() > 0) {
            $best = $scoredProducts->first();
            $second = $scoredProducts->get(1);

            $isStrongMatch = $best['match_score'] >= 80;

            $isUnambiguous = !$second ||
                $best['match_score'] > $second['match_score'];

            if ($isStrongMatch && $isUnambiguous) {
                $matchedProduct = $candidates->first();
            }
        }

        $results[] = [
            'line_index' => $line['line_index'] ?? $index,
            'matched_product' => $matchedProduct,
            'candidates' => $candidates,
        ];
    }

    return response()->json([
        'success' => true,
        'data' => $results,
    ]);
}
    public function show($id)
    {
        $storeId = Auth::user()->store_id;
        $product = Product::where('store_id', $storeId)->where('id', $id)->first();

        if (! $product) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found',
            ], 404);
        }

        $product->load('images');

        return response()->json([
            'status' => true,
            'product' => $product,
            // The edit form uses this to lock "Allow loose selling" / "Units per pack"
            'loose_locked' => $this->productHasStockHistory((int) $product->id),
        ], 200);
    }

    private function isPharmacyStore($storeId): bool
    {
        return collect(FeatureService::storeFeatures($storeId))->contains('pharmacy');
    }

    /**
     * Once a product has purchase, stock or sales history its stock unit is fixed.
     * Changing loose selling or the pack size after that would silently change the meaning
     * of every stored quantity and price.
     */
    private function productHasStockHistory(int $productId): bool
    {
        return DB::table('inventories')->where('product_id', $productId)->whereNull('deleted_at')->exists()
            || DB::table('purchase_lines')->where('product_id', $productId)->whereNull('deleted_at')->exists()
            || DB::table('sales_bill_lines')->where('product_id', $productId)->exists();
    }

    // PATCH /api/products/{id}/details   (sirf description / product_info; baaki product ko haath nahi lagata)
    public function updateDetails(Request $request, $id)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $product) {
            return response()->json(['status' => false, 'message' => 'Product not found'], 404);
        }

        $request->validate([
            'description' => 'nullable|string|max:'.ProductDetailsColumns::MAX_DESCRIPTION,
            'product_info' => 'nullable|array|max:'.ProductDetailsColumns::MAX_INFO_ROWS,
            'product_info.*.label' => 'required|string|max:60',
            'product_info.*.value' => 'required|string|max:'.ProductDetailsColumns::MAX_VALUE,
            'merge' => 'nullable|boolean',
        ]);

        $data = ['updated_by' => $user->id];

        if ($request->has('description')) {
            $data['description'] = $this->cleanDescription($request->input('description'));
        }

        if ($request->has('product_info')) {
            $incoming = (array) $request->input('product_info', []);
            $rows = $request->boolean('merge', true)
                ? ProductDetailsColumns::mergeInfo((array) $product->product_info, $incoming)
                : ProductDetailsColumns::mergeInfo([], $incoming);

            if (count($rows) > ProductDetailsColumns::MAX_INFO_ROWS) {
                return response()->json([
                    'status' => false,
                    'message' => 'A product can have at most '.ProductDetailsColumns::MAX_INFO_ROWS.' info rows.',
                ], 422);
            }

            $data['product_info'] = $rows ?: null;
        }

        $product->update($data);

        return response()->json([
            'status' => true,
            'message' => 'Product details updated',
            'product' => $product->fresh(),
        ], 200);
    }

    // GET /api/products/bulk-details-template  -> saare products + abhi ki details (Excel)
    public function downloadDetailsTemplate()
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $rows = Product::where('store_id', $user->store_id)
            ->orderBy('name')
            ->get(['id', 'sku', 'barcode', 'name', 'description', 'product_info'])
            ->map(function ($p) {
                $byLabel = [];
                foreach ((array) $p->product_info as $r) {
                    $byLabel[mb_strtolower((string) ($r['label'] ?? ''))] = (string) ($r['value'] ?? '');
                }

                $row = [
                    'product_id' => $p->id,
                    'sku' => (string) $p->sku,
                    'barcode' => (string) $p->barcode,
                    'name' => $p->name,
                    'description' => (string) $p->description,
                ];
                foreach (ProductDetailsColumns::INFO as $key => $label) {
                    $row[$key] = $byLabel[mb_strtolower($label)] ?? '';
                }

                return $row;
            })
            ->values()
            ->all();

        return Excel::download(new ProductDetailsTemplateExport($rows), 'product-details.xlsx');
    }

    private const DETAILS_MAX_ROWS = 10000;

    // POST /api/products/bulk-details  (multipart: file = filled Excel/CSV)
    // Product product_id / sku / barcode se milta hai. Khali cell = kuch nahi badalta.
    public function bulkUpdateDetails(Request $request)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
        ]);

        set_time_limit(180);

        try {
            $sheetRows = Excel::toCollection(new ProductRowsImport, $request->file('file'))->first() ?? collect();

            if ($sheetRows->count() > self::DETAILS_MAX_ROWS) {
                return response()->json([
                    'status' => false,
                    'message' => 'Too many rows. Maximum allowed is '.self::DETAILS_MAX_ROWS.' per file.',
                ], 422);
            }

            // File mein jo product_id / sku / barcode hain, sirf unhi products ko load karo (pura store nahi)
            $wantIds = $wantSkus = $wantBarcodes = [];
            foreach ($sheetRows as $row) {
                $raw = $row->toArray();
                $i = $this->importText($raw['product_id'] ?? null);
                if ($i !== '' && ctype_digit($i)) {
                    $wantIds[] = (int) $i;
                }
                $s = $this->importText($raw['sku'] ?? null);
                if ($s !== '') {
                    $wantSkus[] = $s;
                }
                $b = $this->importText($raw['barcode'] ?? null);
                if ($b !== '') {
                    $wantBarcodes[] = $b;
                }
            }

            $byId = $bySku = $byBarcode = $loaded = [];
            $remember = function ($p) use (&$byId, &$bySku, &$byBarcode, &$loaded) {
                if (isset($loaded[$p->id])) {
                    return;
                }
                $loaded[$p->id] = true;
                $byId[$p->id] = $p;
                if ($p->sku !== null && $p->sku !== '') {
                    $k = mb_strtolower(trim((string) $p->sku));
                    $bySku[$k] = array_key_exists($k, $bySku) ? false : $p; // false = ek SKU kai products par
                }
                if ($p->barcode !== null && $p->barcode !== '') {
                    $k = mb_strtolower(trim((string) $p->barcode));
                    $byBarcode[$k] = array_key_exists($k, $byBarcode) ? false : $p;
                }
            };

            $base = fn () => Product::where('store_id', $user->store_id)
                ->select(['id', 'store_id', 'name', 'sku', 'barcode', 'product_info']);

            foreach (array_chunk(array_unique($wantIds), 1000) as $c) {
                foreach ($base()->whereIn('id', $c)->get() as $p) {
                    $remember($p);
                }
            }
            foreach (array_chunk(array_unique($wantSkus), 1000) as $c) {
                foreach ($base()->whereIn('sku', $c)->get() as $p) {
                    $remember($p);
                }
            }
            foreach (array_chunk(array_unique($wantBarcodes), 1000) as $c) {
                foreach ($base()->whereIn('barcode', $c)->get() as $p) {
                    $remember($p);
                }
            }

            $total = 0;
            $updated = 0;
            $unchanged = 0;
            $errors = [];

            foreach ($sheetRows as $index => $row) {
                $raw = $row->toArray();
                $rowNumber = $index + 2; // row 1 = heading

                // poori khali row chhod do
                if (! collect($raw)->contains(fn ($v) => trim((string) $v) !== '')) {
                    continue;
                }
                $total++;

                $idCell = $this->importText($raw['product_id'] ?? null);
                $sku = mb_strtolower($this->importText($raw['sku'] ?? null));
                $barcode = mb_strtolower($this->importText($raw['barcode'] ?? null));
                $label = $this->importText($raw['name'] ?? null);

                $product = null;
                if ($idCell !== '' && ctype_digit($idCell)) {
                    $product = $byId[(int) $idCell] ?? null;
                }
                if (! $product && $sku !== '') {
                    $product = $bySku[$sku] ?? null;
                    if ($product === false) {
                        $errors[] = ['row' => $rowNumber, 'name' => $label, 'errors' => ['SKU belongs to more than one product. Use product_id.']];

                        continue;
                    }
                }
                if (! $product && $barcode !== '') {
                    $product = $byBarcode[$barcode] ?? null;
                    if ($product === false) {
                        $errors[] = ['row' => $rowNumber, 'name' => $label, 'errors' => ['Barcode belongs to more than one product. Use product_id.']];

                        continue;
                    }
                }

                if (! $product) {
                    $errors[] = ['row' => $rowNumber, 'name' => $label, 'errors' => ['Product not found (check product_id / sku / barcode).']];

                    continue;
                }

                $rowErrors = [];
                $changes = [];

                $description = trim((string) ($raw['description'] ?? ''));
                if ($description !== '') {
                    if (mb_strlen($description) > ProductDetailsColumns::MAX_DESCRIPTION) {
                        $rowErrors[] = 'Description is too long (max '.ProductDetailsColumns::MAX_DESCRIPTION.' characters).';
                    } else {
                        $changes['description'] = $description;
                    }
                }

                $incoming = [];
                foreach (ProductDetailsColumns::INFO as $key => $infoLabel) {
                    $value = trim((string) ($raw[$key] ?? ''));
                    if ($value === '') {
                        continue;
                    }
                    if (mb_strlen($value) > ProductDetailsColumns::MAX_VALUE) {
                        $rowErrors[] = "{$infoLabel} is too long (max ".ProductDetailsColumns::MAX_VALUE.' characters).';

                        continue;
                    }
                    $incoming[] = ['label' => $infoLabel, 'value' => $value];
                }

                if ($incoming) {
                    $merged = ProductDetailsColumns::mergeInfo((array) $product->product_info, $incoming);
                    if (count($merged) > ProductDetailsColumns::MAX_INFO_ROWS) {
                        $rowErrors[] = 'Too many info rows (max '.ProductDetailsColumns::MAX_INFO_ROWS.').';
                    } else {
                        $changes['product_info'] = $merged;
                    }
                }

                if ($rowErrors) {
                    $errors[] = ['row' => $rowNumber, 'name' => $product->name, 'errors' => $rowErrors];

                    continue;
                }

                if (! $changes) {
                    $unchanged++;

                    continue;
                }

                try {
                    $changes['updated_by'] = $user->id;
                    $product->update($changes);
                    $updated++;
                } catch (\Throwable $e) {
                    report($e);
                    $errors[] = ['row' => $rowNumber, 'name' => $product->name, 'errors' => ['Could not save this product.']];
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Bulk details update completed.',
                'summary' => [
                    'total_rows' => $total,
                    'updated' => $updated,
                    'unchanged' => $unchanged,
                    'failed' => count($errors),
                ],
                'errors' => $errors,
            ], 200);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => config('app.debug') ? $e->getMessage() : 'Could not read this file. Please use the downloaded template.',
            ], 422);
        }
    }

    private function cleanDescription($text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    // [{label, value}] -> khali rows hata do, trim karo, max 20; kuch na bache to null
    private function cleanProductInfo($rows): ?array
    {
        if (! is_array($rows)) {
            return null;
        }

        $clean = [];
        foreach ($rows as $row) {
            $label = trim((string) ($row['label'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($label === '' || $value === '') {
                continue;
            }
            $clean[] = ['label' => $label, 'value' => $value];
            if (count($clean) >= 20) {
                break;
            }
        }

        return $clean ?: null;
    }

    private function cleanLooseUnit($unit): string
    {
        $unit = mb_strtolower(trim((string) $unit));

        return $unit !== '' ? mb_substr($unit, 0, 20) : 'tablet';
    }

    private function generateEan13Barcode()
    {
        // Generate first 12 digits
        $base = str_pad(mt_rand(0, 999999999999), 12, '0', STR_PAD_LEFT);

        // Calculate checksum
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $digit = (int) $base[$i];
            $sum += ($i % 2 === 0) ? $digit : $digit * 3;
        }

        $checkDigit = (10 - ($sum % 10)) % 10;

        // Final barcode
        return $base.$checkDigit;
    }

    /** $count naye EAN13 barcode, jo DB mein nahi hain (chunked check, bulk import ke liye) */
    private function freshBarcodes(int $count): array
    {
        $found = [];

        while (count($found) < $count) {
            $cand = [];
            while (count($cand) < ($count - count($found)) + 20) {
                $cand[$this->generateEan13Barcode()] = true;
            }
            $cand = array_keys($cand);

            $taken = [];
            foreach (array_chunk($cand, 2000) as $chunk) {
                foreach (DB::table('products')->whereIn('barcode', $chunk)->pluck('barcode') as $t) {
                    $taken[$t] = true;
                }
            }

            foreach ($cand as $c) {
                if (! isset($taken[$c]) && count($found) < $count) {
                    $found[$c] = true;
                }
            }
        }

        return array_keys($found);
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string',
                'sku' => 'nullable|string|unique:products,sku',
                // Online store product page (Blinkit jaisi details)
                'description' => 'nullable|string|max:5000',
                'product_info' => 'nullable|array|max:20',
                'product_info.*.label' => 'required|string|max:60',
                'product_info.*.value' => 'required|string|max:1500',
                'barcode' => 'nullable|string', // This will be the Manufacturer barcode if scanned
                'is_price_override' => 'nullable|boolean',
                'sale_type' => 'nullable|in:unit,weight',
                'plu_code' => 'nullable|digits_between:1,5|required_if:sale_type,weight',
                'price_per_kg' => 'nullable|numeric|min:0|required_if:sale_type,weight',

                // Pharmacy columns
                'salt_composition' => 'nullable|string|max:255',
                'manufacturer' => 'nullable|string|max:255',
                'drug_schedule' => 'nullable|in:none,G,H,H1,X',
                'requires_prescription' => 'nullable|boolean',
                'pack_type' => 'nullable|string|max:30',
                'units_per_pack' => 'nullable|integer|min:1',
                'allow_loose' => 'nullable|boolean',
                'loose_unit' => 'nullable|string|max:20',
            ]);

            $user = Auth::user();
            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = Auth::user()->store_id;

            $barcode = $request->barcode;

            if (empty($barcode)) {
                do {
                    $barcode = $this->generateEan13Barcode();
                    $exists = Product::where('barcode', $barcode)->exists();
                } while ($exists);
            } else {
                $exists = Product::where('barcode', $barcode)->exists();
                if ($exists) {
                    return response()->json(['status' => false, 'message' => 'Product with this barcode already exists'], 422);
                }
            }

            $pharmacy = $request->only([
                'salt_composition', 'manufacturer', 'drug_schedule',
                'requires_prescription', 'pack_type', 'units_per_pack',
            ]);

            $pharmacy['drug_schedule'] = $pharmacy['drug_schedule'] ?? 'none';
            // if H, H1, X then prescription always required
            if (in_array($pharmacy['drug_schedule'], ['H', 'H1', 'X'], true)) {
                $pharmacy['requires_prescription'] = true;
            }

            // Loose (single unit) selling is available only for pharmacy stores
            $allowLoose = $this->isPharmacyStore($storeId) && $request->boolean('allow_loose');

            if ($allowLoose && (int) ($pharmacy['units_per_pack'] ?? 0) < 2) {
                return response()->json([
                    'status' => false,
                    'message' => 'Units per pack must be at least 2 to allow loose selling.',
                ], 422);
            }

            $product = Product::create(array_merge([
                'store_id' => $storeId,
                'sku' => $request->sku,
                'barcode' => $barcode, // Master barcode
                'name' => $request->name,
                'brand_id' => $request->brand_id,
                'category_id' => $request->category_id,
                'manufacturer' => Brand::where('id', $request->brand_id)->value('name'),
                'hsn_code' => $request->hsn_code,
                'gst_rate_id' => $request->gst_rate_id,
                'gst_inclusive' => $request->gst_inclusive ?? 0,
                'is_price_override' => $request->input('is_price_override', 0),
                'sale_type' => $request->input('sale_type', 'unit'),
                'plu_code' => $request->plu_code,
                'price_per_kg' => $request->price_per_kg,
                'description' => $this->cleanDescription($request->input('description')),
                'product_info' => $this->cleanProductInfo($request->input('product_info')),
                'created_by' => Auth::id(),
            ], $pharmacy));

            if ($allowLoose) {
                // forceFill: works even if the columns are not in Product::$fillable
                $product->forceFill([
                    'allow_loose' => 1,
                    'loose_unit' => $this->cleanLooseUnit($request->input('loose_unit')),
                ])->save();
            }

            return response()->json([
                'status' => true,
                'message' => 'Product created successfully',
                'product' => $product,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while creating the product',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $request->validate([
                'name' => 'required|string',
                'is_price_override' => 'nullable|boolean',
                'barcode' => 'nullable|string|unique:products,barcode,'.$id,
                // Online store product page (Blinkit jaisi details)
                'description' => 'nullable|string|max:5000',
                'product_info' => 'nullable|array|max:20',
                'product_info.*.label' => 'required|string|max:60',
                'product_info.*.value' => 'required|string|max:1500',
                'sale_type' => 'nullable|in:unit,weight',
                'plu_code' => 'nullable|digits_between:1,5|required_if:sale_type,weight',
                'price_per_kg' => 'nullable|numeric|min:0|required_if:sale_type,weight',

                // Pharmacy columns
                'salt_composition' => 'nullable|string|max:255',
                'manufacturer' => 'nullable|string|max:255',
                'drug_schedule' => 'nullable|in:none,G,H,H1,X',
                'requires_prescription' => 'nullable|boolean',
                'pack_type' => 'nullable|string|max:30',
                'units_per_pack' => 'nullable|integer|min:1',
                'allow_loose' => 'nullable|boolean',
                'loose_unit' => 'nullable|string|max:20',
            ]);

            $user = Auth::user();

            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = Auth::user()->store_id;

            $product = Product::where('store_id', $storeId)->where('id', $id)->first();

            if (! $product) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product not found',
                ], 404);
            }

            // Loose selling rules (pharmacy only)
            $looseUpdate = null;

            if ($request->has('allow_loose') && $this->isPharmacyStore($storeId)) {
                $wantLoose = $request->boolean('allow_loose');
                $newPackSize = $request->has('units_per_pack')
                    ? (int) $request->input('units_per_pack')
                    : (int) $product->units_per_pack;

                if ($wantLoose && $newPackSize < 2) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Units per pack must be at least 2 to allow loose selling.',
                    ], 422);
                }

                $looseChanged = $wantLoose !== (bool) $product->allow_loose
                    || ($wantLoose && $newPackSize !== (int) $product->units_per_pack);

                if ($looseChanged && $this->productHasStockHistory((int) $product->id)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Loose selling and pack size cannot be changed after this product has purchase or sales history. Create a new product instead.',
                    ], 422);
                }

                $looseUpdate = [
                    'allow_loose' => $wantLoose ? 1 : 0,
                    'loose_unit' => $wantLoose ? $this->cleanLooseUnit($request->input('loose_unit')) : null,
                ];
            }

            $product->update([
                'name' => $request->name,
                'sku' => $request->sku,
                'barcode' => $request->barcode,
                'brand_id' => $request->brand_id,
                'manufacturer' => $request->has('brand_id')
                    ? Brand::where('id', $request->brand_id)->value('name')
                    : $product->manufacturer,
                'category_id' => $request->category_id,
                'hsn_code' => $request->hsn_code,
                'gst_rate_id' => $request->gst_rate_id,
                'gst_inclusive' => $request->gst_inclusive ?? 0,
                'is_price_override' => $request->has('is_price_override')
                    ? (int) $request->input('is_price_override')
                    : $product->is_price_override,
                'sale_type' => $request->input('sale_type', $product->sale_type),
                'plu_code' => $request->has('plu_code') ? $request->plu_code : $product->plu_code,
                'price_per_kg' => $request->has('price_per_kg') ? $request->price_per_kg : $product->price_per_kg,
                'description' => $request->has('description')
                    ? $this->cleanDescription($request->input('description'))
                    : $product->description,
                'product_info' => $request->has('product_info')
                    ? $this->cleanProductInfo($request->input('product_info'))
                    : $product->product_info,
                'updated_by' => Auth::id(),
            ]);

            $pharmacy = $request->only([
                'salt_composition', 'manufacturer', 'drug_schedule',
                'requires_prescription', 'pack_type', 'units_per_pack',
            ]);
            if (array_key_exists('drug_schedule', $pharmacy) && in_array($pharmacy['drug_schedule'], ['H', 'H1', 'X'], true)) {
                $pharmacy['requires_prescription'] = true;
            }
            if (! empty($pharmacy)) {
                $product->update($pharmacy);
            }

            if ($looseUpdate !== null) {
                // forceFill: works even if the columns are not in Product::$fillable
                $product->forceFill($looseUpdate)->save();
            }

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully',
                'product' => $product,
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {

            $storeId = Auth::user()->store_id;

            $product = Product::where('store_id', $storeId)->where('id', $id)->first();

            if (! $product) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product not found',
                ], 404);
            }

            $barcodeChanged = $request->filled('barcode')
                && $request->barcode !== $product->barcode;

            $product->update([
                'name' => $request->name,
                'sku' => $request->sku,
                'barcode' => $request->barcode,
                'brand_id' => $request->brand_id,
                'category_id' => $request->category_id,
                'hsn_code' => $request->hsn_code,
                'gst_rate_id' => $request->gst_rate_id,
                'gst_inclusive' => $request->gst_inclusive ?? 0,
                'is_price_override' => $request->input('is_price_override', 0),
                'sale_type' => $request->input('sale_type', $product->sale_type),
                'plu_code' => $request->plu_code,
                'price_per_kg' => $request->price_per_kg,
                'updated_by' => Auth::id(),
            ]);

            if ($barcodeChanged) {
                $product->inventories()->update(['batch_barcode' => $request->barcode]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully',
                'product' => $product,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while updating the product',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateSellingPrice(Request $request, $inventoryId)
    {
        try {
            $user = Auth::user();

            $request->validate([
                'selling_price' => 'required|numeric|min:0.01',
            ]);

            // Find inventory
            $inventory = Inventory::with('product')->find($inventoryId);

            if (! $inventory) {
                return response()->json([
                    'status' => false,
                    'message' => 'Inventory not found',
                ], 404);
            }

            // Check is_override from PRODUCTS table
            $product = $inventory->product;

            if (! $product || $product->store_id !== $user->store_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product not found',
                ], 404);
            }

            // Manager/cashier can only override prices for their own assigned branch
            if (in_array($user->role, ['manager', 'cashier'], true)) {
                $allowedBranchIds = $user->branches()->pluck('branches.id')->toArray();
                if (! in_array((int) $inventory->branch_id, $allowedBranchIds, true)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized - This inventory item does not belong to your branch',
                    ], 403);
                }
            }

            // Product must have is_override = 1
            if ((int) $product->is_price_override !== 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'Price override is not allowed for this product',
                    'is_price_override' => 0,
                ], 403);
            }

            // Update price in INVENTORY table
            $inventory->selling_price = $request->selling_price;
            $inventory->save();

            return response()->json([
                'status' => true,
                'message' => 'Selling price updated successfully',

                'inventory_id' => $inventory->id,
                'product_id' => $product->id,

                // Updated inventory price
                'selling_price' => (float) $inventory->selling_price,

                // From PRODUCTS table
                'is_price_override' => (int) $product->is_price_override,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to update selling price',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // POST /api/products/{id}/image   (multipart: image)
    public function uploadImage(Request $request, $id)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'])) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $product) {
            return response()->json(['status' => false, 'message' => 'Product not found'], 404);
        }

        // SVG is intentionally not allowed (it can hide scripts)
        $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ]);

        $old = $product->image;
        $path = $request->file('image')->store("products/{$user->store_id}", 'public');

        $product->update(['image' => $path, 'updated_by' => $user->id]);

        // Main (pehli) photo badlo; baaki photos jaisi hain waisi rehne do
        $first = $product->images()->first();
        if ($first) {
            $first->update(['path' => $path]);
        } else {
            $product->images()->create(['path' => $path, 'sort_order' => 0]);
        }

        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }

        return response()->json([
            'status' => true,
            'message' => 'Product image updated',
            'image_url' => $product->image_url,
            'product' => $product,
        ], 200);
    }

    // DELETE /api/products/{id}/image
    public function deleteImage($id)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'])) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $product) {
            return response()->json(['status' => false, 'message' => 'Product not found'], 404);
        }

        // Main (pehli) photo hatao; agar aur photos hain to agli main ban jaati hai
        $first = $product->images()->first();
        if ($first) {
            Storage::disk('public')->delete($first->path);
            $first->delete();
        } elseif ($product->image) {
            Storage::disk('public')->delete($product->image);
        }
        $this->syncMainImage($product, $user->id);

        return response()->json(['status' => true, 'message' => 'Product image removed'], 200);
    }

    // POST /api/products/{id}/images   (multipart: images[])  — max 4 photos per product
    public function uploadImages(Request $request, $id)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'])) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $product) {
            return response()->json(['status' => false, 'message' => 'Product not found'], 404);
        }

        $max = Product::MAX_IMAGES;

        // SVG is intentionally not allowed (it can hide scripts)
        $request->validate([
            'images' => ['required', 'array', 'min:1', "max:{$max}"],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ]);

        $files = $request->file('images');
        $existing = $product->images()->count();

        if ($existing + count($files) > $max) {
            return response()->json([
                'status' => false,
                'message' => "A product can have at most {$max} images. This product already has {$existing}.",
            ], 422);
        }

        $order = $existing ? ((int) $product->images()->max('sort_order')) + 1 : 0;

        foreach ($files as $file) {
            $path = $file->store("products/{$user->store_id}", 'public');
            $product->images()->create(['path' => $path, 'sort_order' => $order++]);
        }

        $this->syncMainImage($product, $user->id);

        return response()->json([
            'status' => true,
            'message' => 'Product images updated',
            'images' => $product->images()->get(),
            'image_url' => $product->fresh()->image_url,
        ], 200);
    }

    // DELETE /api/products/{id}/images/{imageId}
    public function deleteImageById($id, $imageId)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'])) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 403);
        }

        $product = Product::where('store_id', $user->store_id)->where('id', $id)->first();

        if (! $product) {
            return response()->json(['status' => false, 'message' => 'Product not found'], 404);
        }

        $image = ProductImage::where('product_id', $product->id)->where('id', $imageId)->first();

        if (! $image) {
            return response()->json(['status' => false, 'message' => 'Image not found'], 404);
        }

        Storage::disk('public')->delete($image->path);
        $image->delete();

        $this->syncMainImage($product, $user->id);

        return response()->json(['status' => true, 'message' => 'Product image removed'], 200);
    }

    // "Parle-G 100g", "parle_g 100G", "PARLE G  100g" teeno ek hi key: chhote akshar; letters/numbers ke alawa sab (space, -, _, . ...) ek space
    private function imageKey(string $text): string
    {
        $text = mb_strtolower(trim($text));

        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text));
    }

    // Store ke products: key => [product ids], SKU / barcode / naam teeno ke liye
    private function buildImageLookup(int $storeId): array
    {
        $lookup = ['sku' => [], 'barcode' => [], 'name' => []];

        foreach (DB::table('products')
            ->where('store_id', $storeId)
            ->whereNull('deleted_at')
            ->select('id', 'name', 'sku', 'barcode')
            ->cursor() as $row) {
            foreach (['sku' => $row->sku, 'barcode' => $row->barcode, 'name' => $row->name] as $type => $value) {
                $key = $this->imageKey((string) $value);
                if ($key !== '') {
                    $lookup[$type][$key][] = (int) $row->id;
                }
            }
        }

        return $lookup;
    }

    // File ke naam se product ids aur kis se mila (sku / barcode / name). SKU sabse pehle.
    private function findProductsForImage(array $lookup, string $stem): array
    {
        $key = $this->imageKey($stem);

        if ($key === '') {
            return [[], null];
        }

        foreach (['sku', 'barcode', 'name'] as $type) {
            if (! empty($lookup[$type][$key])) {
                return [array_values(array_unique($lookup[$type][$key])), $type];
            }
        }

        return [[], null];
    }

    // products.image ko hamesha pehli photo ke saath sync rakho (storefront / list isi se padhte hain)
    private function syncMainImage(Product $product, $userId = null): void
    {
        $first = $product->images()->first();

        $data = ['image' => $first?->path];
        if ($userId) {
            $data['updated_by'] = $userId;
        }

        $product->update($data);
    }

    public function destroy($id)
    {
        try {
            $user = Auth::user();

            if (! in_array($user->role, ['admin', 'manager'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 403);
            }

            $storeId = $user->store_id;

            $product = Product::where('store_id', $storeId)
                ->where('id', $id)
                ->first();

            if (! $product) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product not found',
                ], 404);
            }

            $hasInventory = DB::table('inventories')
                ->where('product_id', $product->id)
                ->exists();

            $hasPurchaseHistory = DB::table('purchase_lines')
                ->where('product_id', $product->id)
                ->exists();

            $hasSalesHistory = DB::table('sales_bill_lines')
                ->where('product_id', $product->id)
                ->exists();

            $hasSalesReturnHistory = DB::table('sales_return_lines')
                ->where('product_id', $product->id)
                ->exists();

            $hasPurchaseReturnHistory = DB::table('purchase_return_lines')
                ->where('product_id', $product->id)
                ->exists();

            if (
                $hasInventory ||
                $hasPurchaseHistory ||
                $hasSalesHistory ||
                $hasSalesReturnHistory ||
                $hasPurchaseReturnHistory
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'This product has inventory or transaction history and cannot be permanently deleted. Mark it inactive instead.',
                ], 409);
            }

            $product->delete();

            return response()->json([
                'status' => true,
                'message' => 'Product deleted successfully',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while deleting the product.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function barcodeImage($id)
    {
        try {
            $storeId = Auth::user()->store_id;

            $product = Product::where('store_id', $storeId)->where('id', $id)->first();

            if (! $product) {
                return response()->json([
                    'status' => false,
                    'message' => 'Product not found',
                ], 404);
            }

            // Validate barcode length
            if (strlen($product->barcode) !== 13) {
                return response()->json(['error' => 'Invalid EAN-13 barcode'], 422);
            }

            // Generate PNG (base64)
            $pngBase64 = DNS1D::getBarcodePNG($product->barcode, 'EAN13', 2.5, 80);
            $png = base64_decode($pngBase64);

            return response($png, 200)
                ->header('Content-Type', 'image/png')
                ->header('X-Product-Name', $product->name)
                ->header('X-Price', $product->selling_price)
                ->header('Content-Length', strlen($png));
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while generating barcode image.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getExpiredStock(Request $request)
    {
        $user = Auth::user();

        if (! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
                'data' => [],
                'total_loss' => 0,
            ], 403);
        }

        $range = $request->input('date_range', 'all');
        $fromDate = null;
        $toDate = null;

        if ($range === 'custom') {
            if ($request->filled('date_from')) {
                $fromDate = Carbon::parse($request->date_from)->startOfDay();
            }
            if ($request->filled('date_to')) {
                $toDate = Carbon::parse($request->date_to)->endOfDay();
            }
        } elseif ($range !== 'all') {
            [$fromDate, $toDate] = match ($range) {
                'today' => [
                    Carbon::today()->startOfDay(),
                    Carbon::today()->endOfDay(),
                ],
                'yesterday' => [
                    Carbon::yesterday()->startOfDay(),
                    Carbon::yesterday()->endOfDay(),
                ],
                'last_7_days' => [
                    Carbon::now()->subDays(6)->startOfDay(),
                    Carbon::now()->endOfDay(),
                ],
                'this_month' => [
                    Carbon::now()->startOfMonth()->startOfDay(),
                    Carbon::now()->endOfDay(),
                ],
                default => [null, null],
            };
        }

        if ($request->filled('from_date')) {
            $fromDate = Carbon::parse($request->from_date)->startOfDay();
        }

        if ($request->filled('to_date')) {
            $toDate = Carbon::parse($request->to_date)->endOfDay();
        }

        if ($fromDate && ! $toDate) {
            $toDate = Carbon::now()->endOfDay();
        }

        if (! $fromDate && $toDate) {
            $fromDate = Carbon::create(2000, 1, 1)->startOfDay();
        }

        if ($user->role === 'admin') {
            $branchQuery = DB::table('branches')->where('store_id', $user->store_id);

            if ($request->filled('branch_id')) {
                $requestedBranchId = (int) $request->branch_id;
                $branchExists = $branchQuery->where('id', $requestedBranchId)->exists();

                if (! $branchExists) {
                    return response()->json([
                        'status' => false,
                        'message' => 'This branch does not belong to your store',
                        'data' => [],
                        'total_loss' => 0,
                    ], 403);
                }

                $branchIds = [$requestedBranchId];
            } else {
                $branchIds = $branchQuery->pluck('id')->toArray();
            }
        } else {
            $branchIds = $user->branches()->pluck('branches.id')->toArray();

            if ($request->filled('branch_id')) {
                $requestedBranchId = (int) $request->branch_id;

                if (! in_array($requestedBranchId, $branchIds, true)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'This branch is not assigned to you',
                        'data' => [],
                        'total_loss' => 0,
                    ], 403);
                }

                $branchIds = [$requestedBranchId];
            }
        }

        if (empty($branchIds)) {
            return response()->json([
                'status' => true,
                'message' => 'No branch available for this user',
                'data' => [],
                'total_loss' => 0,
            ], 200);
        }

        $query = Inventory::with([
            'product' => fn ($q) => $q->withTrashed()->select('id', 'name', 'pack_type', 'loose_unit'),
            'branch:id,name',
        ])
            ->whereIn('branch_id', $branchIds)
            ->whereNotNull('expiry_date')
            ->whereRaw('(qty - sold_qty - COALESCE(expired_qty, 0)) > 0');

        if ($fromDate) {
            $query->whereDate('expiry_date', '>=', $fromDate->toDateString());
        }

        if ($toDate) {
            $query->whereDate('expiry_date', '<=', $toDate->toDateString());
        }

        $query->whereDate('expiry_date', '<', now()->toDateString());

        $expiredBatches = $query
            ->select(
                'id',
                'product_id',
                'branch_id',
                'batch_no',
                'batch_barcode',
                'expiry_date',
                'cost_price',
                'selling_price',
                'qty',
                'sold_qty',
                'expired_qty',
                'units_per_pack',
            )
            ->get()
            ->map(function ($item) {
                $expiredQty = $item->qty - $item->sold_qty - ($item->expired_qty ?? 0);

                return [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product->name ?? '—',
                    'branch_id' => $item->branch_id,
                    'branch_name' => $item->branch->name ?? '—',
                    'batch_no' => $item->batch_no,
                    'batch_barcode' => $item->batch_barcode,
                    'expiry_date' => $item->expiry_date,
                    'expired_qty' => $expiredQty,
                    'expired_label' => StockLabel::format(
                        $expiredQty,
                        (int) ($item->units_per_pack ?? 1),
                        $item->product->pack_type ?? null,
                        $item->product->loose_unit ?? null
                    ),
                    'cost_price' => $item->cost_price,
                    'loss_amount' => $expiredQty * $item->cost_price,
                ];
            });

        return response()->json([
            'status' => true,
            'data' => $expiredBatches,
            'total_loss' => $expiredBatches->sum('loss_amount'),
            'branch_id' => $request->branch_id ?? 'all',
            'from_date' => $fromDate?->toDateString(),
            'to_date' => $toDate?->toDateString(),
        ]);
    }

    private const IMPORT_MAX_ROWS = 100000;

    /**
     * Empty Excel template (headings only) so a new user knows the exact columns.
     */
    public function downloadImportTemplate()
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        return Excel::download(
            new ProductTemplateExport($this->isPharmacyStore($user->store_id)),
            'product-import-template.xlsx'
        );
    }

    public function importExcel(Request $request)
    {
        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
        ]);

        // Large files can take a while (row by row validation).
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        try {
            $storeId = $user->store_id;

            // Pharmacy store: pharmacy columns (salt, manufacturer, schedule, pack, loose ...) are read and saved.
            // Mart store: those columns are ignored, so the mart import works exactly as before.
            $isPharmacy = $this->isPharmacyStore($storeId);

            // This store's GST rates by percent ("5" => id), so a file can say gst_rate = 5 instead of an id.
            $gstIdByRate = [];
            foreach (DB::table('gst_rates')->where('store_id', $storeId)->where('active', 1)->orderBy('id')->get(['id', 'rate']) as $g) {
                $rateKey = $this->importRateKey($g->rate);
                if ($rateKey !== null && ! isset($gstIdByRate[$rateKey])) {
                    $gstIdByRate[$rateKey] = $g->id;
                }
            }

            $sheetRows = Excel::toCollection(
                new ProductRowsImport,
                $request->file('file')
            )->first() ?? collect();

            // Drop completely empty rows, but remember the real Excel row number
            // (+2 because row 1 is the heading row).
            $items = [];
            foreach ($sheetRows as $index => $row) {
                $raw = $row->toArray();

                if (collect($raw)->every(
                    fn ($value) => $value === null || trim((string) $value) === ''
                )) {
                    continue;
                }

                $items[] = [
                    'row' => $index + 2,
                    'data' => $this->normalizeImportRow($raw),
                    'raw' => $isPharmacy ? $raw : [],
                    'has_name_column' => array_key_exists('name', $raw),
                ];
            }

            // Poori sheet ab memory se hata do
            unset($sheetRows);

            if (empty($items)) {
                return response()->json([
                    'status' => false,
                    'message' => 'The file has no product rows.',
                ], 422);
            }

            if (! $items[0]['has_name_column']) {
                return response()->json([
                    'status' => false,
                    'message' => 'Column "name" was not found. Please download the template and keep its headings unchanged.',
                ], 422);
            }

            if (count($items) > self::IMPORT_MAX_ROWS) {
                return response()->json([
                    'status' => false,
                    'message' => 'Too many rows. Please import at most '.self::IMPORT_MAX_ROWS.' products at a time.',
                ], 422);
            }

            // One query per column instead of one query per row.
            $existingSkus = $this->existingImportValues('sku', array_column(array_column($items, 'data'), 'sku'));
            $existingBarcodes = $this->existingImportValues('barcode', array_column(array_column($items, 'data'), 'barcode'));

            // Brands / categories of this store, so each name is looked up only once.
            $brandIds = Brand::where('store_id', $storeId)->get(['id', 'name'])
                ->mapWithKeys(fn ($b) => [mb_strtolower($this->importName($b->name)) => $b->id])->all();
            $categoryIds = Category::where('store_id', $storeId)->get(['id', 'name'])
                ->mapWithKeys(fn ($c) => [mb_strtolower($this->importName($c->name)) => $c->id])->all();

            // Names of brands / categories that this import created automatically.
            $createdBrands = [];
            $createdCategories = [];

            // Valid GST rate ids (small table). Unknown ids are left blank instead of failing the row.
            $validGstRateIds = DB::table('gst_rates')->pluck('id')
                ->mapWithKeys(fn ($id) => [(string) $id => true])->all();

            // cost_price is saved only if the products table really has that column
            $hasCostPrice = \Illuminate\Support\Facades\Schema::hasColumn('products', 'cost_price');

            // Jin rows ka barcode khali hai unke liye EAN13 ek saath bana lo (row-by-row exists() query nahi)
            $blankBarcodeRows = count(array_filter($items, fn ($i) => $i['data']['barcode'] === ''));
            $spareBarcodes = $this->freshBarcodes($blankBarcodeRows);

            $seenSkus = [];
            $seenBarcodes = [];
            $created = 0;
            $errors = [];

            foreach ($items as $item) {
                $rowNumber = $item['row'];
                $data = $item['data'];

                // GST rate not available / not found -> save the product with a blank GST rate.
                if ($data['gst_rate_id'] !== null && ! isset($validGstRateIds[$data['gst_rate_id']])) {
                    $data['gst_rate_id'] = null;
                }

                // gst_rate (percent) given and no usable gst_rate_id -> use this store's GST rate with that percent.
                // Unlike a wrong gst_rate_id, an unknown percent skips the row (never a silent blank GST).
                if ($data['gst_rate_id'] === null && $data['gst_rate'] !== null) {
                    $rateKey = $this->importRateKey($data['gst_rate']);

                    if ($rateKey === null || ! isset($gstIdByRate[$rateKey])) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'name' => $data['name'] ?: null,
                            'errors' => ["GST rate {$data['gst_rate']}% is not set up in this store's GST Rates. Add it there first, then import again."],
                        ];

                        continue;
                    }

                    $data['gst_rate_id'] = (string) $gstIdByRate[$rateKey];
                }

                // Pharmacy columns (compulsory on a pharmacy store)
                $pharmacyData = [];
                if ($isPharmacy) {
                    $parsed = PharmacyProductFields::parse($item['raw'], true);

                    if ($parsed['errors']) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'name' => $data['name'] ?: null,
                            'errors' => $parsed['errors'],
                        ];

                        continue;
                    }

                    $pharmacyData = $parsed['data'];
                }

                $validator = Validator::make($data, [
                    'name' => 'required|string|max:255',
                    'sku' => 'nullable|string|max:255',
                    'barcode' => 'nullable|string|max:255',
                    'brand' => 'nullable|string|max:255',
                    'category' => 'nullable|string|max:255',
                    'hsn_code' => 'nullable|string|max:255',
                    'cost_price' => 'nullable|numeric|min:0',
                    'gst_inclusive' => 'nullable|in:0,1',
                    'is_price_override' => 'nullable|in:0,1',

                    'sale_type' => 'required|in:unit,weight',
                    'plu_code' => 'nullable|string|max:10',
                    'price_per_kg' => 'nullable|numeric|gt:0',

                ]);

                if ($data['sale_type'] === 'weight') {
                    $extraValidator = Validator::make($data, [
                        'plu_code' => 'required|string|max:10',
                        'price_per_kg' => 'required|numeric|gt:0',
                    ]);

                    if ($extraValidator->fails()) {
                        $errors[] = [
                            'row' => $rowNumber,
                            'name' => $data['name'] ?: null,
                            'errors' => $extraValidator->errors()->all(),
                        ];

                        continue;
                    }
                }

                if ($validator->fails()) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'name' => $data['name'] ?: null,
                        'errors' => $validator->errors()->all(),
                    ];

                    continue;
                }

                $skuKey = mb_strtolower($data['sku']);
                $barcodeKey = mb_strtolower($data['barcode']);

                // SKU / barcode are globally unique in the database.
                if ($data['sku'] !== '') {
                    if (isset($existingSkus[$skuKey])) {
                        $errors[] = ['row' => $rowNumber, 'name' => $data['name'], 'errors' => ['SKU already exists: '.$data['sku']]];

                        continue;
                    }
                    if (isset($seenSkus[$skuKey])) {
                        $errors[] = ['row' => $rowNumber, 'name' => $data['name'], 'errors' => ['Duplicate SKU in this file: '.$data['sku']]];

                        continue;
                    }
                }

                if ($data['barcode'] !== '') {
                    if (isset($existingBarcodes[$barcodeKey])) {
                        $errors[] = ['row' => $rowNumber, 'name' => $data['name'], 'errors' => ['Barcode already exists: '.$data['barcode']]];

                        continue;
                    }
                    if (isset($seenBarcodes[$barcodeKey])) {
                        $errors[] = ['row' => $rowNumber, 'name' => $data['name'], 'errors' => ['Duplicate barcode in this file: '.$data['barcode']]];

                        continue;
                    }
                }

                // New brand / category made by THIS row (so we can undo them if the product fails).
                $newBrand = false;
                $newCategory = false;

                DB::beginTransaction();

                try {
                    // Brand / category missing in the store -> created automatically.
                    $brandId = $this->importLookupId(Brand::class, $brandIds, $data['brand'], $storeId, $user->id, $newBrand);
                    $categoryId = $this->importLookupId(Category::class, $categoryIds, $data['category'], $storeId, $user->id, $newCategory);

                    $barcodeToSave = $data['barcode'];

                    if ($barcodeToSave === '') {
                        // pehle se bana kar rakha hua, DB mein na hone wala barcode
                        $barcodeToSave = array_pop($spareBarcodes);
                    }

                    $attributes = [
                        'store_id' => $storeId,
                        'name' => $data['name'],
                        'sku' => $data['sku'] !== '' ? $data['sku'] : null,
                        'barcode' => $barcodeToSave,
                        'brand_id' => $brandId,
                        'category_id' => $categoryId,
                        'hsn_code' => $data['hsn_code'] !== '' ? $data['hsn_code'] : null,
                        'gst_rate_id' => $data['gst_rate_id'],
                        'gst_inclusive' => $data['gst_inclusive'] ?? 0,
                        'is_price_override' => $data['is_price_override'] ?? 0,
                        'created_by' => $user->id,
                        'sale_type' => $data['sale_type'],
                        'plu_code' => $data['plu_code'] !== ''
                            ? $data['plu_code']
                            : null,
                        'price_per_kg' => $data['sale_type'] === 'weight'
                            ? $data['price_per_kg']
                            : null,
                    ];

                    if ($hasCostPrice) {
                        $attributes['cost_price'] = $data['cost_price'] ?? 0;
                    }

                    if ($pharmacyData) {
                        // salt_composition, manufacturer, drug_schedule, requires_prescription,
                        // pack_type, units_per_pack, allow_loose, loose_unit (same rules as ProductController::store)
                        $attributes = array_merge($attributes, $pharmacyData);
                    }

                    Product::create($attributes);

                    DB::commit();

                    if ($newBrand) {
                        $createdBrands[] = $data['brand'];
                    }
                    if ($newCategory) {
                        $createdCategories[] = $data['category'];
                    }

                    if ($data['sku'] !== '') {
                        $seenSkus[$skuKey] = true;
                    }
                    $seenBarcodes[mb_strtolower($barcodeToSave)] = true;

                    $created++;
                } catch (\Throwable $e) {
                    DB::rollBack();

                    // The brand / category created for this row was rolled back too,
                    // so forget it, otherwise the next rows would reuse a dead id.
                    if ($newBrand) {
                        unset($brandIds[mb_strtolower($data['brand'])]);
                    }
                    if ($newCategory) {
                        unset($categoryIds[mb_strtolower($data['category'])]);
                    }

                    report($e);

                    $errors[] = [
                        'row' => $rowNumber,
                        'name' => $data['name'],
                        'errors' => [config('app.debug') ? $e->getMessage() : 'Could not save this product. Check its database constraints.'],
                    ];
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Product import completed.',
                'summary' => [
                    'total_rows' => count($items),
                    'created' => $created,
                    'skipped' => count($errors),
                    'brands_created' => count($createdBrands),
                    'categories_created' => count($createdCategories),
                ],
                'created_brands' => $createdBrands,
                'created_categories' => $createdCategories,
                'errors' => $errors,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Excel import failed. Check the file format and server logs.',
            ], 422);
        }
    }

    private function normalizeImportRow(array $raw): array
    {
        return [
            'name' => $this->importText($raw['name'] ?? null),
            'sku' => $this->importText($raw['sku'] ?? null),
            'barcode' => $this->importText($raw['barcode'] ?? null),
            'brand' => $this->importName($raw['brand'] ?? null),
            'category' => $this->importName($raw['category'] ?? null),
            'hsn_code' => $this->importText($raw['hsn_code'] ?? null),
            'gst_rate_id' => $this->importNumber($raw['gst_rate_id'] ?? null),
            'gst_rate' => $this->importNumber($raw['gst_rate'] ?? null),
            'cost_price' => $this->importNumber($raw['cost_price'] ?? null),
            'gst_inclusive' => $this->importFlag($raw['gst_inclusive'] ?? null),
            'is_price_override' => $this->importFlag($raw['is_price_override'] ?? null),

            'sale_type' => strtolower(
                $this->importText($raw['sale_type'] ?? 'unit')
            ),
            'plu_code' => $this->importText($raw['plu_code'] ?? null),
            'price_per_kg' => $this->importNumber($raw['price_per_kg'] ?? null),
        ];
    }

    private function importText($value): string
    {
        if ($value === null) {
            return '';
        }

        // 8901234567890.0 -> "8901234567890" (no ".0" / scientific notation)
        if (is_float($value) && floor($value) == $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    /** Brand / category name: trimmed and extra inner spaces collapsed ("Tata   Tea " -> "Tata Tea"). */
    private function importName($value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->importText($value)));
    }

    /** "5", "5.0", "5.00", "5%" -> "5" (same key for the file value and the gst_rates.rate column); null if not a number. */
    private function importRateKey($value): ?string
    {
        $text = str_replace(['%', ' '], '', trim((string) $value));

        if ($text === '' || ! is_numeric($text)) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $text, 2, '.', ''), '0'), '.');
    }

    private function importNumber($value): ?string
    {
        $text = str_replace([',', '₹', ' '], '', $this->importText($value));

        return $text === '' ? null : $text;
    }

    /** Accepts 1/0, yes/no, y/n, true/false. Anything else is left as-is so validation rejects it. */
    private function importFlag($value): ?string
    {
        $text = mb_strtolower($this->importText($value));

        if ($text === '') {
            return null;
        }
        if (in_array($text, ['1', 'yes', 'y', 'true'], true)) {
            return '1';
        }
        if (in_array($text, ['0', 'no', 'n', 'false'], true)) {
            return '0';
        }

        return $text;
    }

    /** Which of these SKUs/barcodes already exist in the products table? (lowercased lookup map) */
    private function existingImportValues(string $column, array $values): array
    {
        $values = array_values(array_unique(array_filter($values, fn ($v) => $v !== '' && $v !== null)));
        $found = [];

        foreach (array_chunk($values, 500) as $chunk) {
            foreach (DB::table('products')->whereIn($column, $chunk)->pluck($column) as $existing) {
                $found[mb_strtolower((string) $existing)] = true;
            }
        }

        return $found;
    }

    /** Find (or create once) a brand/category by name for this store. */
    private function importLookupId(string $model, array &$cache, string $name, $storeId, $userId, bool &$wasCreated = false): ?int
    {
        $wasCreated = false;

        if ($name === '') {
            return null;
        }

        $key = mb_strtolower($name);

        if (! isset($cache[$key])) {
            $cache[$key] = $model::create([
                'store_id' => $storeId,
                'name' => $name,
                'created_by' => $userId,
            ])->id;

            $wasCreated = true;
        }

        return (int) $cache[$key];
    }

    public function bulkUploadImages(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:zip|max:51200',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = Auth::user();

        if (! $user || ! in_array($user->role, ['admin', 'manager'])) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized access.',
            ], 403);
        }

        if (! class_exists(\ZipArchive::class)) {
            return response()->json([
                'status' => false,
                'message' => 'PHP ZIP extension is not enabled.',
            ], 500);
        }

        $zip = new \ZipArchive;

        $openResult = $zip->open($request->file('file')->getRealPath());

        if ($openResult !== true) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to open ZIP file.',
            ], 422);
        }

        $totalFiles = 0;
        $updated = 0;
        $notFound = 0;
        $failed = 0;

        $results = [];
        $processedSkus = [];

        $storeId = $user->store_id;

        // File ke naam se product dhundhne ke liye: SKU, barcode aur naam ki list (ek hi baar)
        $lookup = $this->buildImageLookup((int) $storeId);

        try {
            // Maximum 1000 ZIP entries
            if ($zip->numFiles > 1000) {
                return response()->json([
                    'status' => false,
                    'message' => 'ZIP file contains too many entries. Maximum allowed is 1000.',
                ], 422);
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {

                $entryName = $zip->getNameIndex($i);

                if (! $entryName) {
                    continue;
                }

                // Normalize Windows and Linux paths
                $entryName = str_replace('\\', '/', $entryName);

                // Skip directories
                if (str_ends_with($entryName, '/')) {
                    continue;
                }

                // Get filename from root or nested folder
                $filename = basename($entryName);

                $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

                // Only supported image formats
                if (! in_array($extension, ['jpg', 'jpeg', 'png', 'webp'])) {
                    continue;
                }

                $totalFiles++;

                // Maximum 5 MB per image
                $fileStat = $zip->statIndex($i);
                $fileSize = $fileStat['size'] ?? 0;

                if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'status' => 'failed',
                        'reason' => 'Invalid image size. Maximum allowed is 5 MB.',
                    ];

                    continue;
                }

                // File ka naam (extension ke bina) = product ka SKU, barcode ya naam
                $sku = trim(pathinfo($filename, PATHINFO_FILENAME));

                if ($sku === '') {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'status' => 'failed',
                        'reason' => 'The file name is empty.',
                    ];

                    continue;
                }

                // Photo number: SKU.jpg = photo 1, SKU_2.jpg = photo 2 ... SKU_4.jpg = photo 4
                $slot = 1;

                // Read image contents
                $contents = $zip->getFromIndex($i);

                if ($contents === false) {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'failed',
                        'reason' => 'Unable to read image from ZIP.',
                    ];

                    continue;
                }

                // Verify actual image MIME type
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $mimeType = $finfo->buffer($contents);

                $allowedMimes = [
                    'jpg' => ['image/jpeg'],
                    'jpeg' => ['image/jpeg'],
                    'png' => ['image/png'],
                    'webp' => ['image/webp'],
                ];

                if (! in_array($mimeType, $allowedMimes[$extension] ?? [])) {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'failed',
                        'reason' => 'Invalid image format or file extension mismatch.',
                    ];

                    continue;
                }

                // Product dhundho: pehle SKU, phir barcode, phir product ka naam
                [$ids, $matchedBy] = $this->findProductsForImage($lookup, $sku);

                // "Name_2.jpg" / "SKU_2.jpg" -> photo number 2 (pehle poora naam try hota hai)
                if (! $ids && preg_match('/^(.+)_([2-4])$/', $sku, $m)) {
                    [$baseIds, $baseBy] = $this->findProductsForImage($lookup, $m[1]);
                    if ($baseIds) {
                        $ids = $baseIds;
                        $matchedBy = $baseBy;
                        $sku = $m[1];
                        $slot = (int) $m[2];
                    }
                }

                if (! $ids) {
                    $notFound++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'not_found',
                        'reason' => 'No product found with this SKU, barcode or name.',
                    ];

                    continue;
                }

                if (count($ids) > 1) {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'failed',
                        'reason' => $matchedBy === 'name'
                            ? 'More than one product has this name. Rename the file using the product SKU or barcode.'
                            : "More than one product has this {$matchedBy}.",
                    ];

                    continue;
                }

                // Ek hi ZIP me same product + same photo number do baar nahi
                $dupKey = $ids[0].'#'.$slot;
                if (isset($processedSkus[$dupKey])) {
                    $failed++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'failed',
                        'reason' => 'Another file in this ZIP is already used for this product and photo number.',
                    ];

                    continue;
                }
                $processedSkus[$dupKey] = true;

                $product = Product::where('store_id', $storeId)->find($ids[0]);

                if (! $product) {
                    $notFound++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'not_found',
                        'reason' => 'Product not found.',
                    ];

                    continue;
                }

                $oldImage = null;
                $newPath = null;

                try {
                    $newPath = 'products/'.$storeId.'/'.
                        \Illuminate\Support\Str::uuid().'.'.$extension;

                    // Save new image
                    $saved = Storage::disk('public')->put($newPath, $contents);

                    if (! $saved) {
                        throw new \RuntimeException('Unable to save image.');
                    }

                    // Is photo number par jo photo hai use badlo; na ho to agli khali jagah par jodo
                    $gallery = $product->images()->get();
                    $target = $gallery->get($slot - 1);
                    $oldImage = $target?->path ?? ($slot === 1 ? $product->image : null);

                    if ($target) {
                        $target->update(['path' => $newPath]);
                    } else {
                        $product->images()->create([
                            'path' => $newPath,
                            'sort_order' => $gallery->isEmpty() ? 0 : ((int) $gallery->max('sort_order')) + 1,
                        ]);
                    }

                    // products.image = pehli photo
                    $this->syncMainImage($product, $user->id);

                    // Delete old image after successful update
                    if (
                        $oldImage &&
                        $oldImage !== $newPath &&
                        Storage::disk('public')->exists($oldImage)
                    ) {
                        Storage::disk('public')->delete($oldImage);
                    }

                    $updated++;

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'matched_by' => $matchedBy,
                        'photo_no' => $slot,
                        'status' => 'updated',
                        'message' => 'Product image uploaded successfully.',
                    ];

                } catch (\Throwable $e) {

                    // Remove newly uploaded image if update fails
                    if ($newPath && Storage::disk('public')->exists($newPath)) {
                        Storage::disk('public')->delete($newPath);
                    }

                    $failed++;

                    \Log::error('Bulk product image upload failed', [
                        'sku' => $sku,
                        'error' => $e->getMessage(),
                    ]);

                    $results[] = [
                        'file' => $filename,
                        'sku' => $sku,
                        'status' => 'failed',
                        'reason' => 'Failed to update product image.',
                    ];
                }
            }

        } finally {
            $zip->close();
        }

        return response()->json([
            'status' => true,
            'message' => 'Bulk image upload completed.',
            'summary' => [
                'total_files' => $totalFiles,
                'updated' => $updated,
                'not_found' => $notFound,
                'failed' => $failed,
            ],
            'results' => $results,
        ]);
    }
}