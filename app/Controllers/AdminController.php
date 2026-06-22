<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session, Request, AuditLog};
use App\Models\{Order, User, Product, PromoCode, SiteSettings, NavItem, Category};
use Minishlink\WebPush\{VAPID, WebPush, Subscription};

class AdminController
{
    private function adminNav(): array
    {
        return []; // template'e geçirilecek ortak veri için yer tutucu
    }    // ─── Dashboard ──────────────────────────────────────
    public function dashboard(Request $req): void
    {
        Security::requireAdmin();

        $today        = Order::statsToday();
        $thisMonth    = Order::statsThisMonth();
        $totalRev     = Order::statsTotalRevenue();
        $daily        = Order::dailyStats(7);
        $topProds     = Order::topProducts(5);
        $pending      = \Core\Database::fetch("SELECT COUNT(*) as c FROM orders WHERE payment_status='pending'")['c'] ?? 0;
        $paid         = \Core\Database::fetch("SELECT COUNT(*) as c FROM orders WHERE payment_status='paid'")['c'] ?? 0;
        $totalUsers   = \Core\Database::fetch('SELECT COUNT(*) as c FROM users')['c'] ?? 0;
        $recentOrders = Order::all(10);

        echo TwigFactory::make()->render('admin/dashboard.html.twig', [
            'today'         => $today,
            'this_month'    => $thisMonth,
            'total_revenue' => $totalRev,
            'daily_stats'   => $daily,
            'top_products'  => $topProds,
            'pending'       => $pending,
            'paid'          => $paid,
            'total_users'   => $totalUsers,
            'recent_orders' => $recentOrders,
        ]);
    }

    // ─── Orders List ──────────────────────────────────────
    public function orders(Request $req): void
    {
        Security::requireAdmin();
        $payStatus     = $req->query('status', '');
        $fulfillStatus = $req->query('fulfill', '');
        $q    = trim($req->query('q', ''));
        $page = max(1, (int)$req->query('page', '1'));

        $orders = Order::allFiltered($payStatus, $fulfillStatus, $q, $page);
        $total  = Order::countFiltered($payStatus, $fulfillStatus, $q);
        $pages  = max(1, (int)ceil($total / 30));

        echo TwigFactory::make()->render('admin/orders.html.twig', [
            'orders'         => $orders,
            'total'          => $total,
            'page'           => $page,
            'pages'          => $pages,
            'status_filter'  => $payStatus,
            'fulfill_filter' => $fulfillStatus,
            'q'              => $q,
        ]);
    }

    public function markPaid(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) Order::markPaid($id);
        AuditLog::record('admin.order.mark_paid', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), ['order_id' => $id]);
        Session::flash('success', "Sipariş #{$id} ödendi olarak işaretlendi.");
        Security::redirect('/manage/orders/' . $id);
    }

    public function cancelOrder(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) Order::cancel($id);
        AuditLog::record('admin.order.cancel', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), ['order_id' => $id]);
        Session::flash('success', "Sipariş #{$id} iptal edildi.");
        Security::redirect('/manage/orders/' . $id);
    }

    public function orderDetail(Request $req, array $params): void
    {
        Security::requireAdmin();
        $id    = (int)($params['id'] ?? 0);
        $order = Order::findById($id);
        if (!$order) Security::abort(404);
        $items = Order::itemsFor($id);
        echo TwigFactory::make()->render('admin/order_detail.html.twig', [
            'order' => $order,
            'items' => $items,
        ]);
    }

    public function orderUpdateStatus(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id           = (int)($params['id'] ?? 0);
        $payStatus    = $req->post('payment_status', '');
        $fulfillStatus = $req->post('fulfillment_status', '');
        if ($id > 0) Order::updateStatus($id, $payStatus, $fulfillStatus);
        AuditLog::record('admin.order.status_update', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), [
            'order_id' => $id, 'pay' => $payStatus, 'fulfill' => $fulfillStatus,
        ]);
        Session::flash('success', 'Sipariş durumu güncellendi.');
        Security::redirect('/manage/orders/' . $id);
    }

    public function orderNote(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id   = (int)($params['id'] ?? 0);
        $note = $req->post('admin_note', '');
        if ($id > 0) Order::setAdminNote($id, $note);
        Session::flash('success', 'Not kaydedildi.');
        Security::redirect('/manage/orders/' . $id);
    }

    public function ordersExport(Request $req): void
    {
        Security::requireAdmin();
        $payStatus    = $req->query('status', '');
        $fulfillStatus = $req->query('fulfill', '');
        $q = trim($req->query('q', ''));

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="siparisler_' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-cache');

        // BOM for Excel UTF-8 compatibility
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        if ($out === false) exit;
        foreach (Order::exportRows($payStatus, $fulfillStatus, $q) as $row) {
            fputcsv($out, $row, ';');
        }
        fclose($out);
        exit;
    }

    // ─── User Management ──────────────────────────────────────
    public function users(Request $req): void
    {
        Security::requireAdmin();
        $users = \Core\Database::fetchAll(
            'SELECT u.*, COUNT(o.id) as order_count
             FROM users u
             LEFT JOIN orders o ON o.user_id = u.id
             GROUP BY u.id
             ORDER BY u.created_at DESC'
        );
        echo TwigFactory::make()->render('admin/users.html.twig', ['users' => $users]);
    }

    public function changeRole(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $targetId = (int)($params['id'] ?? 0);
        $self     = (int)(Session::getAuthUser()['id'] ?? 0);

        if ($targetId === $self) {
            Session::flash('error', 'Kendi rolünüzü değiştiremezsiniz.');
            Security::redirect('/manage/users');
        }

        $newRole = in_array($req->post('role'), ['customer', 'admin']) ? $req->post('role') : 'customer';
        \Core\Database::run('UPDATE users SET role = ? WHERE id = ?', [$newRole, $targetId]);
        AuditLog::record('admin.user.role_change', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), [
            'target_user_id' => $targetId, 'new_role' => $newRole,
        ]);
        Session::flash('success', 'Kullanıcı rolü güncellendi.');
        Security::redirect('/manage/users');
    }

    public function deleteUser(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $targetId = (int)($params['id'] ?? 0);
        $self     = (int)(Session::getAuthUser()['id'] ?? 0);

        if ($targetId === $self) {
            Session::flash('error', 'Kendi hesabınızı silemezsiniz.');
            Security::redirect('/manage/users');
        }

        \Core\Database::run('UPDATE orders SET user_id = NULL WHERE user_id = ?', [$targetId]);
        \Core\Database::run('DELETE FROM users WHERE id = ?', [$targetId]);
        AuditLog::record('admin.user.delete', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), [
            'target_user_id' => $targetId,
        ]);
        Session::flash('success', 'Kullanıcı silindi.');
        Security::redirect('/manage/users');
    }

    public function userDetail(Request $req, array $params): void
    {
        Security::requireAdmin();
        $id   = (int)($params['id'] ?? 0);
        $user = \Core\Database::fetch('SELECT * FROM users WHERE id = ?', [$id]);
        if (!$user) Security::abort(404);
        $orders = Order::findByUserId($id);
        echo TwigFactory::make()->render('admin/user_detail.html.twig', [
            'user'   => $user,
            'orders' => $orders,
        ]);
    }

    // ─── Product Management ────────────────────────────────────
    public function products(Request $req): void
    {
        Security::requireAdmin();
        $products = Product::allAdmin();
        echo TwigFactory::make()->render('admin/products.html.twig', [
            'products'   => $products,
            'categories' => Category::allAdmin(),
        ]);
    }

    public function productCreate(Request $req): void
    {
        Security::requireAdmin();
        echo TwigFactory::make()->render('admin/product_form.html.twig', [
            'product'    => null,
            'packages'   => [],
            'action'     => '/manage/products/create',
            'categories' => Category::all(),
        ]);
    }

    public function productStore(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $name  = trim($req->post('name', ''));
        $slug  = trim($req->post('slug', ''));
        $desc  = trim($req->post('description', ''));

        if ($name === '' || $slug === '') {
            Session::flash('error', 'Ürün adı ve slug zorunludur.');
            Security::redirect('/manage/products/create');
        }

        // Slug format validation
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            Session::flash('error', 'Slug yalnızca küçük harf, rakam ve tire içerebilir.');
            Security::redirect('/manage/products/create');
        }

        if (Product::slugExists($slug)) {
            Session::flash('error', 'Bu slug zaten kullanımda.');
            Security::redirect('/manage/products/create');
        }

        $productId = Product::create($name, $slug, $desc, (int)$req->post('category_id', 0) ?: null, $req->postRaw('delivery_options', ''));
        $packages  = $this->parsePackages($req);
        Product::upsertPackages($productId, $packages);

        // Görseller
        $this->handleMediaUploads($productId);

        Session::flash('success', "\"$name\" ürünü oluşturuldu.");
        Security::redirect('/manage/products');
    }

    public function productEdit(Request $req, array $params): void
    {
        Security::requireAdmin();
        $id      = (int)($params['id'] ?? 0);
        $product = Product::findById($id);
        if (!$product) Security::abort(404);

        $packages = Product::allPackagesAdmin($id);
        $images   = Product::images($id);
        echo TwigFactory::make()->render('admin/product_form.html.twig', [
            'product'    => $product,
            'packages'   => $packages,
            'images'     => $images,
            'categories' => Category::all(),
            'action'     => "/manage/products/{$id}/edit",
        ]);
    }

    public function productUpdate(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $id      = (int)($params['id'] ?? 0);
        $product = Product::findById($id);
        if (!$product) Security::abort(404);

        $name = trim($req->post('name', ''));
        $slug = trim($req->post('slug', ''));
        $desc = trim($req->post('description', ''));

        if ($name === '' || $slug === '') {
            Session::flash('error', 'Ürün adı ve slug zorunludur.');
            Security::redirect("/manage/products/{$id}/edit");
        }

        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            Session::flash('error', 'Slug yalnızca küçük harf, rakam ve tire içerebilir.');
            Security::redirect("/manage/products/{$id}/edit");
        }

        if (Product::slugExists($slug, $id)) {
            Session::flash('error', 'Bu slug başka bir ürün tarafından kullanılıyor.');
            Security::redirect("/manage/products/{$id}/edit");
        }

        Product::update($id, $name, $slug, $desc, (int)$req->post('category_id', 0) ?: null, $req->postRaw('delivery_options', ''));
        $packages = $this->parsePackages($req);
        Product::upsertPackages($id, $packages);

        // Yeni görseller ekle
        $this->handleMediaUploads($id);

        Session::flash('success', "\"$name\" güncellendi.");
        Security::redirect("/manage/products/{$id}/edit");
    }

    public function productToggle(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) Product::toggle($id);
        Session::flash('success', 'Ürün durumu güncellendi.');
        Security::redirect('/manage/products');
    }

    public function productDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $id      = (int)($params['id'] ?? 0);
        $product = Product::findById($id);
        if (!$product) Security::abort(404);

        $filenames = Product::delete($id);
        foreach ($filenames as $filename) {
            $path = BASE_PATH . '/public/uploads/products/' . $filename;
            if (file_exists($path)) @unlink($path);
        }

        $name = $product['name'] ?? "#{$id}";
        Session::flash('success', "\"{$name}\" ürünü silindi.");
        Security::redirect('/manage/products');
    }

    /** Parse package rows from POST: pkg_qty[], pkg_price[], pkg_custom[] arrays */
    private function parsePackages(Request $req): array
    {
        $all       = $req->all();
        $qtys      = array_map('intval',   (array)($all['pkg_qty']    ?? []));
        $prices    = array_map('floatval', (array)($all['pkg_price']  ?? []));
        $customs   = (array)($all['pkg_custom'] ?? []);
        $result    = [];
        foreach ($qtys as $i => $qty) {
            $price     = $prices[$i] ?? 0.0;
            $customQty = isset($customs[$i]) && $customs[$i] === '1' ? 1 : 0;
            if ($qty > 0 && $price > 0) {
                $result[] = [
                    'qty'              => $qty,
                    'price'            => round($price, 2),
                    'allow_custom_qty' => $customQty,
                ];
            }
        }
        return $result;
    }

    // ─── Promo Code Management ────────────────────────────────
    public function promos(Request $req): void
    {
        Security::requireAdmin();
        $promos = PromoCode::all();
        echo TwigFactory::make()->render('admin/promos.html.twig', [
            'promos' => $promos,
        ]);
    }

    public function promoCreate(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $code = trim($req->post('code', ''));
        $type = $req->post('type', 'percentage');

        if ($code === '' || !in_array($type, ['percentage', 'fixed'])) {
            Session::flash('error', 'Geçersiz promo kodu verisi.');
            Security::redirect('/manage/promos');
        }

        if (!preg_match('/^[A-Z0-9_-]{2,50}$/', strtoupper($code))) {
            Session::flash('error', 'Kod yalnızca büyük harf, rakam, tire ve alt çizgi içerebilir (2-50 karakter).');
            Security::redirect('/manage/promos');
        }

        PromoCode::create([
            'code'          => $code,
            'type'          => $type,
            'value'         => $req->post('value', 0),
            'min_order_usd' => $req->post('min_order_usd', 0),
            'max_uses'      => $req->post('max_uses', 1),
            'expires_at'    => $req->post('expires_at', ''),
        ]);

        Session::flash('success', strtoupper($code) . ' promo kodu oluşturuldu.');
        Security::redirect('/manage/promos');
    }

    public function promoToggle(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) PromoCode::toggle($id);
        Session::flash('success', 'Promo kodu durumu güncellendi.');
        Security::redirect('/manage/promos');
    }

    public function promoDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) PromoCode::delete($id);
        Session::flash('success', 'Promo kodu silindi.');
        Security::redirect('/manage/promos');
    }

    // ─── Homepage Management ──────────────────────────────────
    public function homepage(Request $req): void
    {
        Security::requireAdmin();
        $settings = SiteSettings::all();

        // Decode features for the form
        $features = [];
        if (!empty($settings['home_features'])) {
            $features = json_decode($settings['home_features'], true) ?: [];
        }

        // Decode boxes for the form
        $boxes = [];
        if (!empty($settings['home_boxes'])) {
            $boxes = json_decode($settings['home_boxes'], true) ?: [];
        }

        echo TwigFactory::make()->render('admin/homepage.html.twig', [
            'settings' => $settings,
            'features' => $features,
            'boxes'    => $boxes,
        ]);
    }

    public function homepageSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        \ini_set('memory_limit', '512M');

        // ── Load existing boxes ─────────────────────────────────
        $existingJson = SiteSettings::get('home_boxes', '[]');
        $existingBoxes = json_decode($existingJson, true) ?: [];

        // ── Delete checked boxes ────────────────────────────────
        $deleteIds = $_POST['delete_box'] ?? [];
        if (!empty($deleteIds)) {
            foreach ($deleteIds as $delIdx) {
                $delIdx = (int)$delIdx;
                if (isset($existingBoxes[$delIdx])) {
                    // Delete image file
                    $imgPath = $existingBoxes[$delIdx]['image'] ?? '';
                    if ($imgPath) {
                        $fullPath = BASE_PATH . '/public' . $imgPath;
                        // Strip query string
                        $fullPath = preg_replace('/\?.*$/', '', $fullPath);
                        if (\file_exists($fullPath)) {
                            @\unlink($fullPath);
                        }
                    }
                    unset($existingBoxes[$delIdx]);
                }
            }
            $existingBoxes = array_values($existingBoxes); // Re-index
        }

        // ── Update existing box metadata (url, label) ───────────
        $existingUrls   = $_POST['existing_box_url']   ?? [];
        $existingLabels = $_POST['existing_box_label'] ?? [];
        foreach ($existingBoxes as $i => &$box) {
            if (isset($existingUrls[$i])) {
                $box['url'] = trim($existingUrls[$i]);
            }
            if (isset($existingLabels[$i])) {
                $box['label'] = trim($existingLabels[$i]);
            }
        }
        unset($box);

        // ── Upload directory ────────────────────────────────────
        $boxDir = BASE_PATH . '/public/assets/uploads/boxes/';
        try {
            if (!\is_dir($boxDir)) {
                \mkdir($boxDir, 0755, true);
            }
            if (!\is_writable($boxDir)) {
                \chmod($boxDir, 0755);
            }
        } catch (\Throwable $e) {
            \error_log('[Homepage] Box upload dir error: ' . $e->getMessage());
        }

        // ── Process new box uploads ─────────────────────────────
        $newUrls   = $_POST['new_box_url']   ?? [];
        $newLabels = $_POST['new_box_label'] ?? [];
        $newFiles  = $_FILES['new_box_image'] ?? [];

        if (!empty($newFiles['name'])) {
            $allowed = ['image/jpeg', 'image/png', 'image/webp'];

            foreach ($newFiles['name'] as $i => $name) {
                if (empty($newFiles['tmp_name'][$i]) || $newFiles['error'][$i] !== UPLOAD_ERR_OK) {
                    continue;
                }

                $tmpFile = $newFiles['tmp_name'][$i];
                if (!\is_uploaded_file($tmpFile)) {
                    continue;
                }

                $mime = \mime_content_type($tmpFile);
                if (!in_array($mime, $allowed, true)) {
                    continue;
                }

                if ($newFiles['size'][$i] > 5 * 1024 * 1024) {
                    continue;
                }

                // GD re-encode
                $srcImage = null;
                try {
                    \set_error_handler(function (int $errno, string $errstr) {
                        throw new \RuntimeException($errstr, $errno);
                    });

                    $srcImage = match ($mime) {
                        'image/jpeg' => \imagecreatefromjpeg($tmpFile),
                        'image/png'  => \imagecreatefrompng($tmpFile),
                        'image/webp' => \imagecreatefromwebp($tmpFile),
                        default      => false,
                    };

                    if ($srcImage === false) {
                        throw new \RuntimeException('GD create failed');
                    }

                    $filename = 'box_' . time() . '_' . $i . '.webp';
                    $outPath  = $boxDir . $filename;

                    \imagewebp($srcImage, $outPath, 85);
                    \restore_error_handler();

                    $url   = trim($newUrls[$i] ?? '/');
                    $label = trim($newLabels[$i] ?? '');

                    $existingBoxes[] = [
                        'image' => '/assets/uploads/boxes/' . $filename . '?v=' . time(),
                        'url'   => $url ?: '/',
                        'label' => $label,
                    ];

                } catch (\Throwable $e) {
                    \restore_error_handler();
                    \error_log('[Homepage] Box image failed: ' . $e->getMessage());
                } finally {
                    if ($srcImage !== null && $srcImage !== false) {
                        \imagedestroy($srcImage);
                    }
                }
            }
        }

        // ── Save updated boxes ──────────────────────────────────
        SiteSettings::set('home_boxes', json_encode(array_values($existingBoxes), JSON_UNESCAPED_UNICODE));

        AuditLog::record('admin.homepage.save', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), []);
        Session::flash('success', 'Anasayfa içeriği güncellendi.');
        Security::redirect('/manage/homepage');
    }

    // ─── Image Management ─────────────────────────────────────
    public function imageDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $productId = (int)($params['productId'] ?? 0);
        $imageId   = (int)($params['id'] ?? 0);

        $filename = Product::deleteImage($imageId, $productId);
        if ($filename) {
            $path = BASE_PATH . '/public/uploads/products/' . $filename;
            if (file_exists($path)) @unlink($path);
        }

        Session::flash('success', 'Görsel silindi.');
        Security::redirect("/manage/products/{$productId}/edit");
    }

    /**
     * Handle image + video uploads for a product.
     * Images: GD re-encode for security (strips polyglot payloads).
     * Videos: MIME-validated, moved directly (no re-encode, max 50MB).
     */
    private function handleMediaUploads(int $productId): void
    {
        error_log("[UPLOAD] called for product #$productId | _FILES: " . implode(',', array_keys($_FILES)));

        if (!isset($_FILES['media'])) {
            error_log("[UPLOAD] _FILES['media'] not set");
            return;
        }

        $files  = $_FILES['media'];
        $names  = is_array($files['name'])     ? $files['name']     : [$files['name']];
        $tmps   = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
        $errors = is_array($files['error'])    ? $files['error']    : [$files['error']];
        $sizes  = is_array($files['size'])     ? $files['size']     : [$files['size']];

        foreach ($errors as $idx => $err) {
            error_log("[UPLOAD] slot[$idx] err=$err name=" . ($names[$idx] ?? '?') . " size=" . ($sizes[$idx] ?? 0));
        }

        // Skip if no actual file submitted
        $hasAny = false;
        foreach ($errors as $err) {
            if ($err !== UPLOAD_ERR_NO_FILE) { $hasAny = true; break; }
        }
        if (!$hasAny) {
            error_log("[UPLOAD] All UPLOAD_ERR_NO_FILE — skipping");
            return;
        }

        $uploadDir     = BASE_PATH . '/public/uploads/products/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        $allowedImages = ['image/jpeg', 'image/png', 'image/webp'];
        $allowedVideos = ['video/mp4', 'video/webm', 'video/ogg'];
        $maxImage      = 5  * 1024 * 1024;
        $maxVideo      = 50 * 1024 * 1024;
        $sort          = count(\App\Models\Product::images($productId));

        foreach ($names as $i => $name) {
            if ($errors[$i] !== UPLOAD_ERR_OK || empty($tmps[$i])) {
                error_log("[UPLOAD] slot[$i] skipped: err={$errors[$i]}");
                continue;
            }

            $mime = mime_content_type($tmps[$i]);
            error_log("[UPLOAD] slot[$i] MIME=$mime size={$sizes[$i]}");

            // ─── IMAGE ─────────────────────────────────────────
            if (in_array($mime, $allowedImages, true)) {
                if ($sizes[$i] > $maxImage) {
                    error_log("[UPLOAD] slot[$i] IMAGE too large ({$sizes[$i]} > $maxImage)");
                    continue;
                }

                $ext = match($mime) {
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                    default      => 'jpg',
                };

                $srcImage = match($mime) {
                    'image/jpeg' => @imagecreatefromjpeg($tmps[$i]),
                    'image/png'  => @imagecreatefrompng($tmps[$i]),
                    'image/webp' => @imagecreatefromwebp($tmps[$i]),
                    default      => false,
                };

                if (!$srcImage) {
                    error_log("[UPLOAD] slot[$i] GD decode FAILED for $mime");
                    continue;
                }

                $w   = imagesx($srcImage);
                $h   = imagesy($srcImage);
                $dst = imagecreatetruecolor($w, $h);
                if (!$dst) {
                    imagedestroy($srcImage);
                    continue;
                }

                if ($mime === 'image/png') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $w, $h, $transparent);
                }

                imagecopy($dst, $srcImage, 0, 0, 0, 0, $w, $h);
                imagedestroy($srcImage);

                $filename = $productId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $destPath = $uploadDir . $filename;

                $saved = match($mime) {
                    'image/jpeg' => imagejpeg($dst, $destPath, 90),
                    'image/png'  => imagepng($dst, $destPath),
                    'image/webp' => imagewebp($dst, $destPath, 90),
                    default      => false,
                };
                imagedestroy($dst);

                if ($saved && file_exists($destPath)) {
                    error_log("[UPLOAD] slot[$i] IMAGE saved => $filename");
                    \App\Models\Product::addMedia($productId, $filename, 'image', $sort++);
                } else {
                    error_log("[UPLOAD] slot[$i] IMAGE write FAILED to $destPath");
                }
                continue;
            }

            // ─── VIDEO ─────────────────────────────────────────
            if (in_array($mime, $allowedVideos, true)) {
                if ($sizes[$i] > $maxVideo) {
                    error_log("[UPLOAD] slot[$i] VIDEO too large");
                    continue;
                }

                $ext = match($mime) {
                    'video/mp4'  => 'mp4',
                    'video/webm' => 'webm',
                    'video/ogg'  => 'ogv',
                    default      => 'mp4',
                };

                $filename = $productId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $destPath = $uploadDir . $filename;

                if (move_uploaded_file($tmps[$i], $destPath)) {
                    error_log("[UPLOAD] slot[$i] VIDEO saved => $filename");
                    \App\Models\Product::addMedia($productId, $filename, 'video', $sort++);
                } else {
                    error_log("[UPLOAD] slot[$i] VIDEO move FAILED");
                }
                continue;
            }

            error_log("[UPLOAD] slot[$i] unknown MIME=$mime — skipped");
        }
    }


    // ─── Navigation Menu ─────────────────────────────────────
    public function navItems(Request $req): void
    {
        Security::requireAdmin();
        $items = NavItem::allAdmin();
        echo TwigFactory::make()->render('admin/nav.html.twig', ['items' => $items]);
    }

    public function navItemCreate(Request $req): void
    {
        Security::requireAdmin();
        echo TwigFactory::make()->render('admin/nav_form.html.twig', [
            'nav_item' => null,
            'action'   => '/manage/nav/create',
            'parents'  => NavItem::availableParents(),
        ]);
    }

    public function navItemStore(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $label    = trim($req->post('label', ''));
        $pageId   = (int)$req->post('page_id', 0) ?: null;
        $parentId = (int)$req->post('parent_id', 0) ?: null;

        // Dinamik sayfa seçilmisse ve etiket boşsa sayfa başlığını kullan
        if ($label === '' && $pageId) {
            $page  = \App\Models\Page::findById($pageId);
            $label = $page['title'] ?? '';
        }

        if ($label === '') {
            Session::flash('error', 'Etiket zorunludur veya seçilen sayfa bulunamadı.');
            Security::redirect('/manage/nav/create');
        }

        // Sıralama belirtilmemisse (boş veya 0) otomatik hesapla
        $sortInput = trim($req->post('sort_order', ''));
        $sortOrder = ($sortInput !== '' && (int)$sortInput > 0)
            ? (int)$sortInput
            : NavItem::nextSortOrder($parentId);

        NavItem::create([
            'label'      => $label,
            'url'        => trim($req->post('url', '')),
            'page_id'    => $pageId,
            'parent_id'  => $parentId,
            'sort_order' => $sortOrder,
            'target'     => $req->post('target', '_self'),
        ]);

        Session::flash('success', "\"{$label}\" menü öğesi eklendi.");
        Security::redirect('/manage/nav');
    }

    public function navItemEdit(Request $req, array $params): void
    {
        Security::requireAdmin();
        $id   = (int)($params['id'] ?? 0);
        $item = NavItem::findById($id);
        if (!$item) Security::abort(404);

        echo TwigFactory::make()->render('admin/nav_form.html.twig', [
            'nav_item' => $item,
            'action'   => "/manage/nav/{$id}/edit",
            'parents'  => NavItem::availableParents($id),
        ]);
    }

    public function navItemUpdate(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $id   = (int)($params['id'] ?? 0);
        $item = NavItem::findById($id);
        if (!$item) Security::abort(404);

        $label    = trim($req->post('label', ''));
        $pageId   = (int)$req->post('page_id', 0) ?: null;
        $parentId = (int)$req->post('parent_id', 0) ?: null;

        // Dinamik sayfa seçilmisse ve etiket boşsa sayfa başlığını kullan
        if ($label === '' && $pageId) {
            $page  = \App\Models\Page::findById($pageId);
            $label = $page['title'] ?? '';
        }

        if ($label === '') {
            Session::flash('error', 'Etiket zorunludur.');
            Security::redirect("/manage/nav/{$id}/edit");
        }

        NavItem::update($id, [
            'label'      => $label,
            'url'        => trim($req->post('url', '')),
            'page_id'    => $pageId,
            'parent_id'  => $parentId,
            'sort_order' => (int)$req->post('sort_order', 0),
            'target'     => $req->post('target', '_self'),
        ]);

        Session::flash('success', "\"{$label}\" güncellendi.");
        Security::redirect('/manage/nav');
    }

    public function navItemToggle(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) NavItem::toggle($id);
        Session::flash('success', 'Menü öğesi durumu güncellendi.');
        Security::redirect('/manage/nav');
    }

    public function navItemDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) NavItem::delete($id);
        Session::flash('success', 'Menü öğesi silindi.');
        Security::redirect('/manage/nav');
    }

    public function navItemMoveUp(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) {
            $current = NavItem::findById($id);
            if ($current) {
                // Find the item just above (lower sort_order, same parent level)
                $prev = \Core\Database::fetch(
                    "SELECT id, sort_order FROM nav_items
                     WHERE sort_order < ?
                       AND (parent_id <=> ?)
                     ORDER BY sort_order DESC LIMIT 1",
                    [$current['sort_order'], $current['parent_id']]
                );
                if ($prev) {
                    \Core\Database::run('UPDATE nav_items SET sort_order = ? WHERE id = ?', [$prev['sort_order'], $id]);
                    \Core\Database::run('UPDATE nav_items SET sort_order = ? WHERE id = ?', [$current['sort_order'], $prev['id']]);
                }
            }
        }
        Security::redirect('/manage/nav');
    }

    public function navItemMoveDown(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) {
            $current = NavItem::findById($id);
            if ($current) {
                // Find the item just below (higher sort_order, same parent level)
                $next = \Core\Database::fetch(
                    "SELECT id, sort_order FROM nav_items
                     WHERE sort_order > ?
                       AND (parent_id <=> ?)
                     ORDER BY sort_order ASC LIMIT 1",
                    [$current['sort_order'], $current['parent_id']]
                );
                if ($next) {
                    \Core\Database::run('UPDATE nav_items SET sort_order = ? WHERE id = ?', [$next['sort_order'], $id]);
                    \Core\Database::run('UPDATE nav_items SET sort_order = ? WHERE id = ?', [$current['sort_order'], $next['id']]);
                }
            }
        }
        Security::redirect('/manage/nav');
    }

    // ─── Hakkımızda Box Management ─────────────────────────────
    public function about(Request $req): void
    {
        Security::requireAdmin();
        $json  = SiteSettings::get('about_boxes', '[]');
        $boxes = json_decode($json, true) ?: [];
        echo TwigFactory::make()->render('admin/about.html.twig', ['boxes' => $boxes]);
    }

    public function aboutSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $title   = trim($req->post('title', ''));
        $summary = trim($req->post('summary', ''));

        if ($title === '' || $summary === '') {
            Session::flash('error', 'Başlık ve özet zorunludur.');
            Security::redirect('/manage/about');
        }

        $json  = SiteSettings::get('about_boxes', '[]');
        $boxes = json_decode($json, true) ?: [];

        $boxes[] = [
            'icon'    => trim($req->post('icon', '')),
            'title'   => $title,
            'summary' => $summary,
            'detail'  => $req->postRaw('detail', ''),
        ];

        SiteSettings::set('about_boxes', json_encode($boxes, JSON_UNESCAPED_UNICODE));
        Session::flash('success', "\"$title\" box eklendi.");
        Security::redirect('/manage/about');
    }

    public function aboutBoxDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $index = (int)($params['index'] ?? -1);
        $json  = SiteSettings::get('about_boxes', '[]');
        $boxes = json_decode($json, true) ?: [];

        if ($index >= 0 && isset($boxes[$index])) {
            array_splice($boxes, $index, 1);
            SiteSettings::set('about_boxes', json_encode(array_values($boxes), JSON_UNESCAPED_UNICODE));
            Session::flash('success', 'Box silindi.');
        }

        Security::redirect('/manage/about');
    }

    public function aboutBoxEdit(Request $req, array $params): void
    {
        Security::requireAdmin();
        $index = (int)($params['index'] ?? -1);
        $json  = SiteSettings::get('about_boxes', '[]');
        $boxes = json_decode($json, true) ?: [];

        if ($index < 0 || !isset($boxes[$index])) {
            Session::flash('error', 'Box bulunamadı.');
            Security::redirect('/manage/about');
        }

        echo TwigFactory::make()->render('admin/about_edit.html.twig', [
            'box'   => $boxes[$index],
            'index' => $index,
        ]);
    }

    public function aboutBoxUpdate(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $index = (int)($params['index'] ?? -1);
        $json  = SiteSettings::get('about_boxes', '[]');
        $boxes = json_decode($json, true) ?: [];

        if ($index < 0 || !isset($boxes[$index])) {
            Session::flash('error', 'Box bulunamadı.');
            Security::redirect('/manage/about');
        }

        $title   = trim($req->post('title', ''));
        $summary = trim($req->post('summary', ''));

        if ($title === '' || $summary === '') {
            Session::flash('error', 'Başlık ve özet zorunludur.');
            Security::redirect("/manage/about/{$index}/edit");
        }

        $boxes[$index] = [
            'icon'    => trim($req->post('icon', '')),
            'title'   => $title,
            'summary' => $summary,
            'detail'  => $req->postRaw('detail', ''),
        ];

        SiteSettings::set('about_boxes', json_encode(array_values($boxes), JSON_UNESCAPED_UNICODE));
        Session::flash('success', "\"$title\" güncellendi.");
        Security::redirect('/manage/about');
    }


    // ─── Category Management ───────────────────────────────────
    public function categories(Request $req): void
    {
        Security::requireAdmin();
        $cats = Category::allAdmin();
        echo TwigFactory::make()->render('admin/categories.html.twig', ['categories' => $cats]);
    }

    public function categoryCreate(Request $req): void
    {
        Security::requireAdmin();
        echo TwigFactory::make()->render('admin/category_form.html.twig', [
            'category' => null,
            'action'   => '/manage/categories/create',
        ]);
    }

    public function categoryStore(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $name = trim($req->post('name', ''));
        $slug = trim($req->post('slug', ''));

        if ($name === '' || $slug === '') {
            Session::flash('error', 'Ad ve slug zorunludur.');
            Security::redirect('/manage/categories/create');
        }
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            Session::flash('error', 'Slug yalnızca küçük harf, rakam ve tire içerebilir.');
            Security::redirect('/manage/categories/create');
        }
        if (Category::slugExists($slug)) {
            Session::flash('error', 'Bu slug zaten kullanımda.');
            Security::redirect('/manage/categories/create');
        }

        $id = Category::create([
            'name'        => $name,
            'slug'        => $slug,
            'description' => trim($req->post('description', '')),
            'sort_order'  => (int)$req->post('sort_order', 0),
        ]);

        Session::flash('success', "\"{$name}\" kategorisi oluşturuldu.");
        Security::redirect("/manage/categories/{$id}/edit");
    }

    public function categoryEdit(Request $req, array $params): void
    {
        Security::requireAdmin();
        $id  = (int)($params['id'] ?? 0);
        $cat = Category::findById($id);
        if (!$cat) Security::abort(404);

        echo TwigFactory::make()->render('admin/category_form.html.twig', [
            'category' => $cat,
            'action'   => "/manage/categories/{$id}/edit",
        ]);
    }

    public function categoryUpdate(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $id  = (int)($params['id'] ?? 0);
        $cat = Category::findById($id);
        if (!$cat) Security::abort(404);

        $name = trim($req->post('name', ''));
        $slug = trim($req->post('slug', ''));

        if ($name === '' || $slug === '') {
            Session::flash('error', 'Ad ve slug zorunludur.');
            Security::redirect("/manage/categories/{$id}/edit");
        }
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            Session::flash('error', 'Slug formatı hatalı.');
            Security::redirect("/manage/categories/{$id}/edit");
        }
        if (Category::slugExists($slug, $id)) {
            Session::flash('error', 'Bu slug başka bir kategoride kullanılıyor.');
            Security::redirect("/manage/categories/{$id}/edit");
        }

        Category::update($id, [
            'name'        => $name,
            'slug'        => $slug,
            'description' => trim($req->post('description', '')),
            'sort_order'  => (int)$req->post('sort_order', 0),
        ]);

        Session::flash('success', "\"{$name}\" güncellendi.");
        Security::redirect("/manage/categories/{$id}/edit");
    }

    public function categoryToggle(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) Category::toggle($id);
        Session::flash('success', 'Kategori durumu güncellendi.');
        Security::redirect('/manage/categories');
    }

    public function categoryDelete(Request $req, array $params): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($params['id'] ?? 0);
        if ($id > 0) Category::delete($id);
        Session::flash('success', 'Kategori silindi.');
        Security::redirect('/manage/categories');
    }

    // ─── Audit Log View ────────────────────────────────────
    public function auditLog(Request $req): void
    {
        Security::requireAdmin();
        $logs = AuditLog::recent(300);
        echo TwigFactory::make()->render('admin/audit_log.html.twig', ['logs' => $logs]);
    }

    // ─── Site Settings ─────────────────────────────────────
    public function settings(Request $req): void
    {
        Security::requireAdmin();
        $settings = SiteSettings::all();

        // PGP key status
        $pgpReady       = \Core\PgpEncryptor::isReady();
        $pgpFingerprint = \Core\PgpEncryptor::getFingerprint();
        $keyFile        = BASE_PATH . '/config/pgp_public.key';
        $pgpKeyContent  = file_exists($keyFile) ? file_get_contents($keyFile) : '';

        echo TwigFactory::make()->render('admin/settings.html.twig', [
            'settings'        => $settings,
            'pgp_ready'       => $pgpReady,
            'pgp_fingerprint' => $pgpFingerprint,
            'pgp_key_content' => $pgpKeyContent,
        ]);
    }

    public function settingsSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $footerEmail    = trim($req->post('footer_email', ''));
        $footerSimplex  = trim($req->post('footer_simplex', ''));
        $footerTelegram = trim($req->post('footer_telegram', ''));
        $simplexUser    = trim($req->post('simplex_username', ''));
        $simplexInfo    = trim($req->post('simplex_info', ''));
        $courierCities  = trim($req->post('courier_cities', ''));

        // URL güvenlik kontrolü
        foreach (['footer_simplex', 'footer_telegram'] as $field) {
            $val = $req->post($field, '');
            if ($val !== '' && !preg_match('/^https?:\/\//i', $val) && !str_starts_with($val, '/')) {
                Session::flash('error', 'Geçersiz URL formatı: ' . $field);
                Security::redirect('/manage/settings');
            }
        }

        // ── PGP Public Key ──
        $pgpKey = trim($req->postRaw('pgp_public_key') ?? '');
        if ($pgpKey !== '') {
            $result = \Core\PgpEncryptor::validateAndSave($pgpKey);
            if (!$result['valid']) {
                Session::flash('error', '🔐 PGP Hatası: ' . $result['error']);
                Security::redirect('/manage/settings');
            }
            // Save fingerprint to DB for display
            SiteSettings::set('pgp_fingerprint', $result['fingerprint'] ?? '');
        }
        SiteSettings::setMany([
            'footer_email'    => $footerEmail,
            'footer_simplex'  => $footerSimplex,
            'footer_telegram' => $footerTelegram,
            'simplex_username'=> $simplexUser,
            'simplex_info'    => $simplexInfo,
            'courier_cities'  => $courierCities,
        ]);

        AuditLog::record('admin.settings.save', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), [
            'pgp_updated' => $pgpKey !== '',
        ]);
        Session::flash('success', 'Site ayarları kaydedildi.' . ($pgpKey !== '' ? ' PGP anahtarı güncellendi.' : ''));
        Security::redirect('/manage/settings');
    }

    // ─── Appearance (Site Görünümü) ─────────────────────────────────────────────

    public function appearance(Request $req): void
    {
        Security::requireAdmin();
        $settings = SiteSettings::all();

        echo TwigFactory::make()->render('admin/appearance.html.twig', [
            'settings' => $settings,
        ]);
    }

    public function appearanceSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        // ── Memory & limits ──────────────────────────────────────
        // 1080×1920 RGBA → ~8 MB raw + GD overhead; 512 MB is safe
        ini_set('memory_limit', '512M');

        $bgDir  = BASE_PATH . '/public/assets/uploads/bg/';
        $labels = ['bg_desktop' => 'Masaüstü', 'bg_mobile' => 'Mobil'];

        // ── Ensure upload directory exists & is writable ─────────
        try {
            if (!is_dir($bgDir)) {
                mkdir($bgDir, 0755, true);
            }
            if (!is_writable($bgDir)) {
                chmod($bgDir, 0755);
            }
            // Final check
            if (!is_writable($bgDir)) {
                error_log('[Appearance] Upload directory not writable: ' . $bgDir);
                Session::flash('error', 'Yükleme dizini yazılabilir değil. Sunucu yöneticisine bildirin.');
                Security::redirect('/manage/appearance');
            }
        } catch (\Throwable $e) {
            error_log('[Appearance] Directory creation failed: ' . $e->getMessage());
            Session::flash('error', 'Yükleme dizini oluşturulamadı: ' . $e->getMessage());
            Security::redirect('/manage/appearance');
        }

        $updated = false;
        $errors  = [];

        $allowedImages = ['image/jpeg', 'image/png', 'image/webp'];
        $allowedVideos = ['video/mp4', 'video/webm'];
        $allowedAll    = array_merge($allowedImages, $allowedVideos);

        foreach (['bg_desktop', 'bg_mobile'] as $field) {
            $label = $labels[$field];

            if (empty($_FILES[$field]['tmp_name']) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
                continue; // No file selected for this field — skip silently
            }

            $file = $_FILES[$field];

            // ── Upload error check ──────────────────────────────
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = $label . ': Yükleme hatası (kod: ' . $file['error'] . ')';
                \error_log('[Appearance] Upload error for ' . $field . ': code ' . $file['error']);
                continue;
            }

            // ── Security: is_uploaded_file guard ────────────────
            if (!\is_uploaded_file($file['tmp_name'])) {
                $errors[] = $label . ': Geçersiz dosya kaynağı.';
                \error_log('[Appearance] is_uploaded_file failed for ' . $field);
                continue;
            }

            // ── MIME validation ─────────────────────────────────
            $mime = \mime_content_type($file['tmp_name']);
            if (!in_array($mime, $allowedAll, true)) {
                $errors[] = $label . ': Geçersiz dosya formatı (' . $mime . '). JPG, PNG, WebP, MP4 veya WebM yükleyin.';
                continue;
            }

            $isVideo = in_array($mime, $allowedVideos, true);

            // ── Size limit: 50 MB for video, 5 MB for image ────
            $maxSize = $isVideo ? 50 * 1024 * 1024 : 5 * 1024 * 1024;
            $maxLabel = $isVideo ? '50 MB' : '5 MB';
            if ($file['size'] > $maxSize) {
                $errors[] = $label . ': Dosya boyutu ' . $maxLabel . ' sınırını aşıyor.';
                continue;
            }

            if ($isVideo) {
                // ── Video: direct move (no GD processing) ───────
                $ext = $mime === 'video/webm' ? 'webm' : 'mp4';
                $filename = $field . '.' . $ext;
                $outPath  = $bgDir . $filename;

                if (\move_uploaded_file($file['tmp_name'], $outPath)) {
                    SiteSettings::set($field, '/assets/uploads/bg/' . $filename . '?v=' . time());
                    $updated = true;
                } else {
                    $errors[] = $label . ': Video dosyası kaydedilemedi.';
                    \error_log('[Appearance] move_uploaded_file failed for ' . $field);
                }
            } else {
                // ── Image: GD re-encode ─────────────────────────
                $srcImage = null;
                try {
                    \set_error_handler(function (int $errno, string $errstr) {
                        throw new \RuntimeException($errstr, $errno);
                    });

                    $srcImage = match ($mime) {
                        'image/jpeg' => \imagecreatefromjpeg($file['tmp_name']),
                        'image/png'  => \imagecreatefrompng($file['tmp_name']),
                        'image/webp' => \imagecreatefromwebp($file['tmp_name']),
                        default      => false,
                    };

                    if ($srcImage === false) {
                        throw new \RuntimeException('GD imagecreatefrom* returned false');
                    }

                    $filename = $field . '.webp';
                    $outPath  = $bgDir . $filename;

                    $result = \imagewebp($srcImage, $outPath, 85);
                    if (!$result) {
                        throw new \RuntimeException('imagewebp() failed to write output');
                    }

                    \restore_error_handler();

                    SiteSettings::set($field, '/assets/uploads/bg/' . $filename . '?v=' . time());
                    $updated = true;

                } catch (\Throwable $e) {
                    \restore_error_handler();
                    $errors[] = $label . ': Görsel işlenemedi — ' . $e->getMessage();
                    \error_log('[Appearance] GD processing failed for ' . $field . ': ' . $e->getMessage());
                } finally {
                    if ($srcImage !== null && $srcImage !== false) {
                        \imagedestroy($srcImage);
                    }
                }
            }
        }

        // ── Flash result ────────────────────────────────────────
        if (!empty($errors)) {
            Session::flash('error', implode(' | ', $errors));
        }
        if ($updated) {
            AuditLog::record('admin.appearance.save', (int)(Session::getAuthUser()['id'] ?? 0), $req->ip(), []);
            Session::flash('success', 'Arka plan medyası güncellendi.');
        } elseif (empty($errors)) {
            Session::flash('error', 'Lütfen en az bir dosya seçin.');
        }
        Security::redirect('/manage/appearance');
    }

    // ─── Footer Links ─────────────────────────────────────────────────────────

    public function footerLinks(Request $req): void
    {
        Security::requireAdmin();
        echo TwigFactory::make()->render('admin/footer_links.html.twig', [
            'links' => \App\Models\FooterLink::all(),
        ]);
    }

    public function footerLinkCreate(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $label = trim($req->post('label', ''));
        $url   = trim($req->post('url', ''));
        $icon  = trim($req->post('icon', ''));
        $sort  = (int)$req->post('sort_order', 0);

        if ($label === '') {
            Session::flash('error', 'Etiket zorunludur.');
            Security::redirect('/manage/footer-links');
        }

        if ($url !== '' && !preg_match('/^https?:\/\//i', $url) && !str_starts_with($url, '/')) {
            Session::flash('error', 'Geçersiz URL formatı.');
            Security::redirect('/manage/footer-links');
        }

        \App\Models\FooterLink::create($label, $url, $icon, $sort);
        Session::flash('success', '"' . $label . '" linki eklendi.');
        Security::redirect('/manage/footer-links');
    }

    public function footerLinkEdit(Request $req): void
    {
        Security::requireAdmin();
        $id   = (int)($req->routeParams['id'] ?? 0);
        $link = \App\Models\FooterLink::findById($id);
        if (!$link) Security::redirect('/manage/footer-links');

        echo TwigFactory::make()->render('admin/footer_link_edit.html.twig', [
            'link' => $link,
        ]);
    }

    public function footerLinkUpdate(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id   = (int)($req->routeParams['id'] ?? 0);
        $link = \App\Models\FooterLink::findById($id);
        if (!$link) Security::redirect('/manage/footer-links');

        $label = trim($req->post('label', ''));
        $url   = trim($req->post('url', ''));
        $icon  = trim($req->post('icon', ''));
        $sort  = (int)$req->post('sort_order', 0);

        if ($label === '') {
            Session::flash('error', 'Etiket zorunludur.');
            Security::redirect('/manage/footer-links/' . $id . '/edit');
        }

        \App\Models\FooterLink::update($id, $label, $url, $icon, $sort);
        Session::flash('success', 'Link güncellendi.');
        Security::redirect('/manage/footer-links');
    }

    public function footerLinkToggle(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($req->routeParams['id'] ?? 0);
        \App\Models\FooterLink::toggle($id);
        Security::redirect('/manage/footer-links');
    }

    public function footerLinkDelete(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $id = (int)($req->routeParams['id'] ?? 0);
        \App\Models\FooterLink::delete($id);
        Session::flash('success', 'Link silindi.');
        Security::redirect('/manage/footer-links');
    }

    // ─── PWA Management ───────────────────────────────────────────────────────

    /** iOS splash screen target sizes: [width, height] */
    private const SPLASH_SIZES = [
        [1170, 2532],  // iPhone 12/13/14
        [1284, 2778],  // iPhone 12/13/14 Pro Max
        [1125, 2436],  // iPhone X/XS/11 Pro
        [828,  1792],  // iPhone XR/11
        [750,  1334],  // iPhone 6/7/8/SE
        [2048, 2732],  // iPad Pro 12.9"
        [1290, 2796],  // iPhone 14/15/16 Pro Max
        [1179, 2556],  // iPhone 14/15/16 Pro
        [1640, 2360],  // iPad Air / 10th gen
        [1668, 2388],  // iPad Pro 11"
    ];

    public function pwaSettings(Request $req): void
    {
        Security::requireAdmin();

        $settings = SiteSettings::all();

        // ── Auto-generate VAPID keys if missing ──
        $vapidReady = !empty($settings['vapid_public_key']) && !empty($settings['vapid_private_key']);
        if (!$vapidReady && class_exists(VAPID::class)) {
            try {
                $vapid = VAPID::createVapidKeys();
                SiteSettings::setMany([
                    'vapid_public_key'  => $vapid['publicKey'],
                    'vapid_private_key' => $vapid['privateKey'],
                ]);
                $settings['vapid_public_key']  = $vapid['publicKey'];
                $settings['vapid_private_key'] = $vapid['privateKey'];
                $vapidReady = true;
            } catch (\Exception $e) {
                // Silently continue — panel still works, push won't
            }
        }

        // ── Count splash sizes that exist on disk ──
        $splashCount = 0;
        $imgDir = BASE_PATH . '/public/assets/img/';
        foreach (self::SPLASH_SIZES as [$w, $h]) {
            if (file_exists($imgDir . "splash_{$w}x{$h}.png")) {
                $splashCount++;
            }
        }

        // ── Check if icon files exist ──
        $iconExists = false;
        if (!empty($settings['pwa_icon_path'])) {
            $iconExists = file_exists(BASE_PATH . '/public' . $settings['pwa_icon_path']);
        }

        $subCount     = \App\Models\PwaSubscription::count();
        $installCount = \App\Models\PwaInstall::count();

        echo TwigFactory::make()->render('admin/pwa.html.twig', [
            'settings'       => $settings,
            'install_count'  => $installCount,
            'sub_count'      => $subCount,
            'vapid_ready'    => $vapidReady,
            'splash_count'   => $splashCount,
            'splash_total'   => count(self::SPLASH_SIZES),
            'icon_exists'    => $iconExists,
        ]);
    }

    public function pwaSettingsSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        // Accept hex colour from either the color-picker or the text fallback field
        $themeColor = trim($req->post('pwa_theme_color_text', ''))
                   ?: trim($req->post('pwa_theme_color', ''));
        $bgColor    = trim($req->post('pwa_bg_color_text', ''))
                   ?: trim($req->post('pwa_bg_color', ''));

        $data = [];
        if ($themeColor !== '') $data['pwa_theme_color'] = $themeColor;
        if ($bgColor    !== '') $data['pwa_bg_color']    = $bgColor;

        $iconDir = BASE_PATH . '/public/assets/img/';
        if (!is_dir($iconDir)) mkdir($iconDir, 0755, true);

        // ── Icon upload (GD re-encode for security) ──
        if (!empty($_FILES['pwa_icon']['tmp_name'])) {
            $file    = $_FILES['pwa_icon'];
            $allowed = ['image/png', 'image/jpeg', 'image/webp'];
            $mime    = mime_content_type($file['tmp_name']);

            if (!in_array($mime, $allowed, true)) {
                Session::flash('error', 'Geçersiz ikon dosyası. PNG, JPEG veya WebP yükleyin.');
                Security::redirect('/manage/pwa');
            }
            if ($file['size'] > 2 * 1024 * 1024) {
                Session::flash('error', 'İkon dosyası 2 MB\'ı geçemez.');
                Security::redirect('/manage/pwa');
            }

            $srcImage = match($mime) {
                'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
                'image/png'  => @imagecreatefrompng($file['tmp_name']),
                'image/webp' => @imagecreatefromwebp($file['tmp_name']),
                default      => false,
            };

            if (!$srcImage) {
                Session::flash('error', 'İkon dosyası işlenemedi — bozuk dosya.');
                Security::redirect('/manage/pwa');
            }

            // Save 512px version (GD re-encode)
            $w512 = imagesx($srcImage);
            $h512 = imagesy($srcImage);
            $dst512 = imagecreatetruecolor($w512, $h512);
            if ($dst512 === false) {
                imagedestroy($srcImage);
                Session::flash('error', 'İkon işlenirken bellek hatası.');
                Security::redirect('/manage/pwa');
            }
            imagealphablending($dst512, false);
            imagesavealpha($dst512, true);
            $t = imagecolorallocatealpha($dst512, 0, 0, 0, 127);
            if ($t !== false) imagefilledrectangle($dst512, 0, 0, $w512, $h512, $t);
            imagecopy($dst512, $srcImage, 0, 0, 0, 0, $w512, $h512);
            imagepng($dst512, $iconDir . 'pwa-icon-512.png');
            imagedestroy($dst512);

            // Create 192px version
            $small = imagecreatetruecolor(192, 192);
            if ($small === false) {
                imagedestroy($srcImage);
                Session::flash('error', 'İkon işlenirken bellek hatası.');
                Security::redirect('/manage/pwa');
            }
            imagealphablending($small, false);
            imagesavealpha($small, true);
            $t = imagecolorallocatealpha($small, 0, 0, 0, 127);
            if ($t !== false) imagefilledrectangle($small, 0, 0, 192, 192, $t);
            imagecopyresampled($small, $srcImage, 0, 0, 0, 0, 192, 192, imagesx($srcImage), imagesy($srcImage));
            imagepng($small, $iconDir . 'pwa-icon-192.png');
            imagedestroy($small);
            imagedestroy($srcImage);

            $data['pwa_icon_path'] = '/assets/img/pwa-icon-512.png';
        }

        // ── Splash screen upload — auto-resize to all iOS sizes ──
        if (!empty($_FILES['pwa_splash']['tmp_name'])) {
            $file    = $_FILES['pwa_splash'];
            $allowed = ['image/png', 'image/jpeg', 'image/webp'];
            $mime    = mime_content_type($file['tmp_name']);

            if (!in_array($mime, $allowed, true)) {
                Session::flash('error', 'Geçersiz splash dosyası. PNG, JPEG veya WebP yükleyin.');
                Security::redirect('/manage/pwa');
            }
            if ($file['size'] > 5 * 1024 * 1024) {
                Session::flash('error', 'Splash dosyası 5 MB\'ı geçemez.');
                Security::redirect('/manage/pwa');
            }

            $srcImage = match($mime) {
                'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
                'image/png'  => @imagecreatefrompng($file['tmp_name']),
                'image/webp' => @imagecreatefromwebp($file['tmp_name']),
                default      => false,
            };

            if (!$srcImage) {
                Session::flash('error', 'Splash resmi işlenemedi — bozuk dosya.');
                Security::redirect('/manage/pwa');
            }

            // Save original as pwa-splash.png (GD re-encode)
            $w = imagesx($srcImage);
            $h = imagesy($srcImage);
            $dst = imagecreatetruecolor($w, $h);
            if ($dst === false) {
                imagedestroy($srcImage);
                Session::flash('error', 'Splash ekranı işlenirken bellek hatası.');
                Security::redirect('/manage/pwa');
            }
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $t = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            if ($t !== false) imagefilledrectangle($dst, 0, 0, $w, $h, $t);
            imagecopy($dst, $srcImage, 0, 0, 0, 0, $w, $h);
            imagepng($dst, $iconDir . 'pwa-splash.png');
            imagedestroy($dst);

            // Generate all iOS splash sizes (center-crop cover)
            $this->generateSplashSizes($srcImage, $iconDir);
            imagedestroy($srcImage);

            $data['pwa_splash_path'] = '/assets/img/pwa-splash.png';
        }

        if (!empty($data)) SiteSettings::setMany($data);

        Session::flash('success', 'PWA ayarları başarıyla kaydedildi.');
        Security::redirect('/manage/pwa');
    }

    /**
     * Generate center-cropped splash PNGs for all iOS device sizes.
     */
    private function generateSplashSizes(\GdImage $src, string $destDir): void
    {
        $srcW = imagesx($src);
        $srcH = imagesy($src);

        foreach (self::SPLASH_SIZES as [$tw, $th]) {
            $scale = max($tw / $srcW, $th / $srcH);
            $srcCropW = (int)round($tw / $scale);
            $srcCropH = (int)round($th / $scale);
            $srcCropX = (int)round(($srcW - $srcCropW) / 2);
            $srcCropY = (int)round(($srcH - $srcCropH) / 2);

            $srcCropX = max(0, min($srcCropX, $srcW - 1));
            $srcCropY = max(0, min($srcCropY, $srcH - 1));
            $srcCropW = min($srcCropW, $srcW - $srcCropX);
            $srcCropH = min($srcCropH, $srcH - $srcCropY);

            $dst = imagecreatetruecolor($tw, $th);
            if ($dst === false) continue;
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $t = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            if ($t !== false) imagefilledrectangle($dst, 0, 0, $tw, $th, $t);

            imagecopyresampled($dst, $src, 0, 0, $srcCropX, $srcCropY, $tw, $th, $srcCropW, $srcCropH);
            imagepng($dst, $destDir . "splash_{$tw}x{$th}.png");
            imagedestroy($dst);
        }
    }

    public function pushSend(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $title = trim($req->post('push_title', ''));
        $body  = trim($req->post('push_body', ''));
        $url   = trim($req->post('push_url', '/'));

        if ($title === '' || $body === '') {
            Session::flash('error', 'Başlık ve içerik zorunludur.');
            Security::redirect('/manage/pwa');
        }

        $settings   = SiteSettings::all();
        $publicKey  = $settings['vapid_public_key']  ?? '';
        $privateKey = $settings['vapid_private_key'] ?? '';

        if ($publicKey === '' || $privateKey === '') {
            Session::flash('error', 'Bildirim sistemi henüz hazır değil. Sayfayı yenileyip tekrar deneyin.');
            Security::redirect('/manage/pwa');
        }

        $subs = \App\Models\PwaSubscription::all();

        if (empty($subs)) {
            Session::flash('error', 'Gönderilecek abone bulunamadı.');
            Security::redirect('/manage/pwa');
        }

        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject'    => 'mailto:admin@shop.local',
                    'publicKey'  => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ]);

            $payload = json_encode([
                'title' => $title,
                'body'  => $body,
                'url'   => $url,
                'icon'  => $settings['pwa_icon_path'] ?? '/assets/img/pwa-icon-192.png',
            ]);

            foreach ($subs as $sub) {
                $subscription = Subscription::create([
                    'endpoint' => $sub['endpoint'],
                    'keys'     => ['p256dh' => $sub['p256dh'], 'auth' => $sub['auth']],
                ]);
                $webPush->queueNotification($subscription, $payload);
            }

            $sent   = 0;
            $failed = 0;
            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    $sent++;
                } else {
                    $failed++;
                    // Remove expired/invalid subscriptions
                    \App\Models\PwaSubscription::delete($report->getRequest()->getUri()->__toString());
                }
            }

            Session::flash('success', "Bildirim gönderildi: {$sent} başarılı, {$failed} başarısız.");
        } catch (\Exception $e) {
            Session::flash('error', 'Gönderim hatası: ' . $e->getMessage());
        }

        Security::redirect('/manage/pwa');
    }
}


