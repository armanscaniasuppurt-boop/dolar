<?php
/**
 * Plugin Name: Price Inquiry System
 * Description: A custom system for managing product price inquiries with WooCommerce sync and expired price handling.
 * Version: 4.3 (Fixed Database Issues)
 * Author: Your Name
 */

if (!defined('ABSPATH')) exit;

// ===================================================================================
// SECTION 1: DATABASE SETUP & HELPERS
// ===================================================================================
register_activation_hook(__FILE__, 'pis_create_database_tables');
function pis_create_database_tables() { 
    global $wpdb; 
    $charset_collate = $wpdb->get_charset_collate(); 
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php'); 
    
    // جدول کارمندان
    $table_employees = $wpdb->prefix . 'pis_employees'; 
    $sql_employees = "CREATE TABLE $table_employees (
        id mediumint(9) NOT NULL AUTO_INCREMENT, 
        username varchar(60) NOT NULL, 
        password varchar(255) NOT NULL, 
        created_at datetime DEFAULT '0000-00-00 00:00:00' NOT NULL, 
        PRIMARY KEY  (id), 
        UNIQUE KEY username (username)
    ) $charset_collate;"; 
    dbDelta($sql_employees); 
    
    // جدول لاگ‌ها
    $table_logs = $wpdb->prefix . 'pis_employee_logs'; 
    $sql_logs = "CREATE TABLE $table_logs (
        id bigint(20) NOT NULL AUTO_INCREMENT, 
        employee_id mediumint(9) NOT NULL, 
        action varchar(50) NOT NULL, 
        log_time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL, 
        PRIMARY KEY  (id)
    ) $charset_collate;"; 
    dbDelta($sql_logs); 
    
    // جدول دسته‌بندی‌ها
    $table_categories = $wpdb->prefix . 'pis_inquiry_categories'; 
    $sql_categories = "CREATE TABLE $table_categories (
        id mediumint(9) NOT NULL AUTO_INCREMENT, 
        name varchar(100) NOT NULL, 
        PRIMARY KEY  (id)
    ) $charset_collate;"; 
    dbDelta($sql_categories); 
    
    // جدول محصولات
    $table_products = $wpdb->prefix . 'pis_inquiry_products'; 
    $sql_products = "CREATE TABLE $table_products (
        id bigint(20) NOT NULL AUTO_INCREMENT, 
        wc_product_id bigint(20) NOT NULL DEFAULT 0, 
        name varchar(255) NOT NULL, 
        category_id mediumint(9) NOT NULL, 
        brand varchar(100) DEFAULT '' NOT NULL, 
        car_models text NOT NULL, 
        price decimal(15, 2) NOT NULL, 
        is_dollar tinyint(1) NOT NULL DEFAULT 0,
        description text NOT NULL, 
        inquiry_interval_days int(11) NOT NULL DEFAULT 7, 
        last_inquiry_date date NOT NULL, 
        PRIMARY KEY  (id), 
        KEY wc_product_id (wc_product_id)
    ) $charset_collate;"; 
    dbDelta($sql_products); 
    
    // جدول تیکت‌ها - این جدول گم شده بود!
    $table_tickets = $wpdb->prefix . 'pis_tickets'; 
    $sql_tickets = "CREATE TABLE $table_tickets (
        id bigint(20) NOT NULL AUTO_INCREMENT, 
        employee_id mediumint(9) NOT NULL, 
        parent_id bigint(20) NOT NULL DEFAULT 0, 
        subject varchar(255) DEFAULT '' NOT NULL, 
        message text NOT NULL, 
        status varchar(20) NOT NULL DEFAULT 'open', 
        is_admin_reply tinyint(1) NOT NULL DEFAULT 0, 
        created_at datetime NOT NULL, 
        updated_at datetime NOT NULL, 
        PRIMARY KEY  (id), 
        KEY employee_id (employee_id), 
        KEY parent_id (parent_id), 
        KEY status (status)
    ) $charset_collate;"; 
    dbDelta($sql_tickets); 
}

// تابع برای بررسی و ایجاد جداول در صورت عدم وجود
function pis_check_database_tables() {
    global $wpdb;
    
    $tables = [
        $wpdb->prefix . 'pis_employees',
        $wpdb->prefix . 'pis_employee_logs', 
        $wpdb->prefix . 'pis_inquiry_categories',
        $wpdb->prefix . 'pis_inquiry_products',
        $wpdb->prefix . 'pis_tickets'
    ];
    
    foreach ($tables as $table) {
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") != $table) {
            pis_create_database_tables();
            break;
        }
    }
}

// بررسی جداول هنگام لود پلاگین
add_action('plugins_loaded', 'pis_check_database_tables');

function pis_format_date_to_jalali($gregorian_date_string, $format = 'Y/m/d H:i') { 
    if (function_exists('parsidate')) { 
        if (strlen($gregorian_date_string) <= 10) { 
            return parsidate('Y/m/d', $gregorian_date_string); 
        } else { 
            return parsidate($format, $gregorian_date_string); 
        } 
    } 
    if (strlen($gregorian_date_string) <= 10) { 
        try { 
            $dt = new DateTime($gregorian_date_string); 
            return $dt->format('Y-m-d'); 
        } catch (Exception $e) { 
            return $gregorian_date_string; 
        } 
    } else { 
        try { 
            $dt = new DateTime($gregorian_date_string); 
            return $dt->format('Y-m-d H:i'); 
        } catch (Exception $e) { 
            return $gregorian_date_string; 
        } 
    } 
}

// ===================================================================================
// SECTION 1.5: CURRENCY CONVERSION
// ===================================================================================
function pis_get_dollar_rate() {
    // Try to get from cache first
    $cached_rate = get_transient('pis_dollar_rate');
    if ($cached_rate !== false) {
        return ['rate' => (float)$cached_rate, 'source' => 'cache'];
    }

    // If not in cache, fetch from URL
    $url = 'https://www.tgju.org/profile/price_dollar_rl';
    $response = wp_remote_get($url, ['timeout' => 10]);

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) != 200) {
        // If fetching fails, use the last known good rate from the database
        $fallback_rate = get_option('pis_last_known_dollar_rate', 0);
        return ['rate' => (float)$fallback_rate, 'source' => 'fallback'];
    }

    $body = wp_remote_retrieve_body($response);
    $dom = new DOMDocument();
    @$dom->loadHTML($body);
    $xpath = new DOMXPath($dom);

    // Query for the specific span
    $nodes = $xpath->query('//span[@data-col="info.last_trade.PDrCotVal"]');

    if ($nodes->length > 0) {
        $rate_str = $nodes->item(0)->nodeValue;
        $rate = (float)str_replace(',', '', $rate_str);

        if ($rate > 0) {
            // Save to cache for 1 hour
            set_transient('pis_dollar_rate', $rate, HOUR_IN_SECONDS);
            // Save to database as the last known good rate
            update_option('pis_last_known_dollar_rate', $rate);
            return ['rate' => $rate, 'source' => 'live'];
        }
    }

    // If everything fails, use the fallback rate
    $fallback_rate = get_option('pis_last_known_dollar_rate', 0);
    return ['rate' => (float)$fallback_rate, 'source' => 'fallback_after_parse_fail'];
}


// ===================================================================================
// SECTION 2: WOOCOMMERCE INTEGRATION
// ===================================================================================
add_action('transition_post_status', 'pis_sync_on_product_publish', 10, 3);
function pis_sync_on_product_publish($new_status, $old_status, $post) { 
    if ('product' !== $post->post_type || 'publish' !== $new_status || 'publish' === $old_status) { 
        return; 
    } 
    if (!function_exists('wc_get_product')) { 
        return; 
    } 
    $post_id = $post->ID; 
    global $wpdb; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table_prods WHERE wc_product_id = %d", $post_id)); 
    if ($exists) { 
        return; 
    } 
    $product = wc_get_product($post_id); 
    if ($product) { 
        $wpdb->insert($table_prods, [
            'wc_product_id' => $post_id, 
            'name' => $product->get_name(), 
            'price' => $product->get_price() ? $product->get_price() : 0, 
            'category_id' => 1, 
            'brand' => 'نامشخص', 
            'description' => $product->get_short_description(), 
            'inquiry_interval_days' => 5, 
            'last_inquiry_date' => current_time('Y-m-d')
        ]); 
    } 
}

function pis_sync_inquiry_update_to_wc($inquiry_product_id, $new_name, $new_price) { 
    if (!function_exists('wc_get_product')) return; 
    global $wpdb; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $wc_product_id = $wpdb->get_var($wpdb->prepare("SELECT wc_product_id FROM $table_prods WHERE id = %d", $inquiry_product_id)); 
    if ($wc_product_id > 0) { 
        $product = wc_get_product($wc_product_id); 
        if ($product) { 
            $product->set_name($new_name); 
            $product->set_regular_price($new_price); 
            try { 
                $product->save(); 
            } catch (Exception $e) { 
                error_log('PIS WC Sync Error: ' . $e->getMessage()); 
            } 
        } 
    } 
}

function pis_is_product_inquiry_overdue($product_id) { 
    if (!$product_id) return false; 
    global $wpdb; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $inquiry_data = $wpdb->get_row($wpdb->prepare("SELECT last_inquiry_date, inquiry_interval_days FROM $table_prods WHERE wc_product_id = %d", $product_id)); 
    if (!$inquiry_data || !$inquiry_data->last_inquiry_date) { 
        return false; 
    } 
    try { 
        $today_timestamp = strtotime(current_time('Y-m-d')); 
        $next_inquiry_timestamp = strtotime($inquiry_data->last_inquiry_date . ' + ' . (int)$inquiry_data->inquiry_interval_days . ' days'); 
        return ($today_timestamp > $next_inquiry_timestamp); 
    } catch (Exception $e) { 
        return false; 
    } 
}

add_filter('woocommerce_is_purchasable', 'pis_make_product_unpurchasable_if_overdue', 10, 2);
function pis_make_product_unpurchasable_if_overdue($is_purchasable, $product) { 
    if ($product && pis_is_product_inquiry_overdue($product->get_id())) { 
        return false; 
    } 
    return $is_purchasable; 
}

add_filter('woocommerce_variation_is_purchasable', 'pis_make_variation_unpurchasable_if_overdue', 10, 2);
function pis_make_variation_unpurchasable_if_overdue($is_purchasable, $variation) { 
    if ($variation && pis_is_product_inquiry_overdue($variation->get_parent_id())) { 
        return false; 
    } 
    return $is_purchasable; 
}

add_filter('woocommerce_get_price_html', 'pis_change_price_display_if_overdue', 100, 2);
function pis_change_price_display_if_overdue($price_html, $product) {
    if (!$product || !$product->get_id()) {
        return $price_html;
    }

    global $wpdb;
    $table_prods = $wpdb->prefix . 'pis_inquiry_products';
    $pis_product = $wpdb->get_row($wpdb->prepare("SELECT price, is_dollar, last_inquiry_date, inquiry_interval_days FROM $table_prods WHERE wc_product_id = %d", $product->get_id()));

    if (!$pis_product) {
        return $price_html;
    }

    $final_price = (float)$pis_product->price;
    $is_rate_stale = false;

    if ($pis_product->is_dollar) {
        $dollar_rate_info = pis_get_dollar_rate();
        $rate = $dollar_rate_info['rate'];

        if ($rate > 0) {
            $final_price = $pis_product->price * $rate;
            if ($dollar_rate_info['source'] !== 'live' && $dollar_rate_info['source'] !== 'cache') {
                $is_rate_stale = true;
            }
        } else {
            return '<p class="pis-expired-price"><strong>برای استعلام قیمت با شماره <a href="tel:02191093660">02191093660</a> تماس بگیرین</strong></p>';
        }
    }

    $is_inquiry_overdue = pis_is_product_inquiry_overdue($product->get_id());

    if ($is_inquiry_overdue || $is_rate_stale) {
        if ($product->is_type('variable')) {
            return '<p class="pis-expired-price"><strong>برای استعلام قیمت با شماره <a href="tel:02191093660">02191093660</a> تماس بگیرین</strong></p>';
        } else {
            return '<span class="pis-expired-price">برای استعلام قیمت با شماره <a href="tel:02191093660">02191093660</a> تماس بگیرین<br><small>(آخرین قیمت ثبت شده: ' . number_format($final_price) . ' تومان)</small></span>';
        }
    }

    if (function_exists('wc_price')) {
        return wc_price($final_price);
    }

    return number_format($final_price) . ' تومان';
}

add_action('woocommerce_variable_add_to_cart', 'pis_replace_variations_with_message_if_overdue', 5);
function pis_replace_variations_with_message_if_overdue() { 
    global $product; 
    if ($product && $product->is_type('variable') && pis_is_product_inquiry_overdue($product->get_id())) { 
        remove_action('woocommerce_variable_add_to_cart', 'woocommerce_variable_add_to_cart', 30); 
    } 
}

// ===================================================================================
// SECTION 3: ADMIN PANEL
// ===================================================================================
add_action('admin_menu', 'pis_add_admin_menu');
function pis_add_admin_menu() { 
    add_menu_page('سیستم استعلام قیمت', 'استعلام قیمت', 'manage_options', 'price-inquiry-system', 'pis_admin_employees_page', 'dashicons-money-alt', 25); 
    add_submenu_page('price-inquiry-system', 'مدیریت کارمندان', 'مدیریت کارمندان', 'manage_options', 'price-inquiry-system', 'pis_admin_employees_page'); 
    add_submenu_page('price-inquiry-system', 'گزارش ورود و خروج', 'گزارش ورود و خروج', 'manage_options', 'pis-logs-page', 'pis_admin_logs_page'); 
    add_submenu_page('price-inquiry-system', 'ورود انبوه کالا', 'ورود انبوه کالا', 'manage_options', 'pis-bulk-import-page', 'pis_admin_bulk_import_page'); 
    add_submenu_page('price-inquiry-system', 'همگام‌سازی با ووکامرس', 'همگام‌سازی با ووکامرس', 'manage_options', 'pis-wc-sync-page', 'pis_admin_wc_sync_page'); 
    add_submenu_page('price-inquiry-system', 'تیکت‌های پرسنل', 'تیکت‌های پرسنل', 'manage_options', 'pis-tickets-admin', 'pis_admin_tickets_page'); 
}

function pis_admin_employees_page() { 
    global $wpdb; 
    $table_employees = $wpdb->prefix . 'pis_employees'; 
    
    if (isset($_POST['pis_add_employee']) && check_admin_referer('pis_add_employee_nonce')) { 
        $username = sanitize_text_field($_POST['username']); 
        $password = $_POST['password']; 
        if (!empty($username) && !empty($password)) { 
            $wpdb->insert($table_employees, [
                'username' => $username, 
                'password' => wp_hash_password($password), 
                'created_at' => current_time('mysql')
            ]); 
            echo '<div class="notice notice-success is-dismissible"><p>کارمند جدید با موفقیت اضافه شد.</p></div>'; 
        } else { 
            echo '<div class="notice notice-error is-dismissible"><p>نام کاربری و رمز عبور نمی‌توانند خالی باشند.</p></div>'; 
        } 
    } 
    
    if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['employee_id']) && isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'pis_delete_employee_'.$_GET['employee_id'])) { 
        $wpdb->delete($table_employees, ['id' => intval($_GET['employee_id'])]); 
        echo '<div class="notice notice-success is-dismissible"><p>کارمند با موفقیت حذف شد.</p></div>'; 
    } 
    
    $employees = $wpdb->get_results("SELECT * FROM $table_employees"); 
    ?> 
    <div class="wrap">
        <h1>مدیریت کارمندان</h1>
        <h2>افزودن کارمند جدید</h2>
        <form method="post">
            <?php wp_nonce_field('pis_add_employee_nonce'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="username">نام کاربری</label></th>
                    <td><input type="text" id="username" name="username" class="regular-text" required /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="password">رمز عبور</label></th>
                    <td><input type="password" id="password" name="password" class="regular-text" required /></td>
                </tr>
            </table>
            <?php submit_button('افزودن کارمند', 'primary', 'pis_add_employee'); ?>
        </form>
        <hr>
        <h2>لیست کارمندان</h2>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>نام کاربری</th>
                    <th>تاریخ ایجاد</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($employees) : foreach ($employees as $employee) : $delete_nonce = wp_create_nonce('pis_delete_employee_'.$employee->id); ?>
                <tr>
                    <td><?php echo esc_html($employee->username); ?></td>
                    <td><?php echo esc_html(pis_format_date_to_jalali($employee->created_at, 'Y/m/d H:i')); ?></td>
                    <td>
                        <a href="<?php echo esc_url(add_query_arg(['action' => 'delete', 'employee_id' => $employee->id, '_wpnonce' => $delete_nonce], admin_url('admin.php?page=price-inquiry-system'))); ?>" onclick="return confirm('آیا از حذف این کارمند مطمئن هستید؟')" class="button button-danger">حذف</a>
                    </td>
                </tr>
                <?php endforeach; else : ?>
                <tr>
                    <td colspan="3">هیچ کارمندی یافت نشد.</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php 
}

function pis_admin_logs_page() { 
    global $wpdb; 
    $logs = $wpdb->get_results("SELECT l.action, l.log_time, e.username FROM {$wpdb->prefix}pis_employee_logs AS l JOIN {$wpdb->prefix}pis_employees AS e ON l.employee_id = e.id ORDER BY l.log_time DESC LIMIT 100");
    ?> 
    <div class="wrap">
        <h1>گزارش ورود و خروج کارمندان</h1>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>نام کاربری</th>
                    <th>عملیات</th>
                    <th>زمان</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($logs) : foreach ($logs as $log) : ?>
                <tr>
                    <td><?php echo esc_html($log->username); ?></td>
                    <td><?php echo ($log->action == 'login') ? 'ورود' : 'خروج'; ?></td>
                    <td><?php echo esc_html(pis_format_date_to_jalali($log->log_time, 'Y/m/d H:i')); ?></td>
                </tr>
                <?php endforeach; else : ?>
                <tr>
                    <td colspan="3">هیچ گزارشی یافت نشد.</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php 
}

function pis_admin_bulk_import_page() { 
    global $wpdb; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    
    if (isset($_POST['pis_bulk_import']) && check_admin_referer('pis_bulk_import_nonce')) { 
        $product_list = sanitize_textarea_field($_POST['product_list']); 
        $category_id = intval($_POST['category_id']); 
        $interval_days = intval($_POST['interval_days']); 
        
        if (empty($product_list) || $category_id <= 0) {
            echo '<div class="notice notice-error is-dismissible"><p>لطفاً لیست کالاها را وارد کرده و یک دسته‌بندی معتبر انتخاب کنید.</p></div>';
        } else {
            $lines = explode("\n", str_replace("\r", "", $product_list)); 
            $imported_count = 0; 
            $error_count = 0; 
            foreach ($lines as $line) { 
                $line = trim($line); 
                if (empty($line)) continue; 
                $parts = explode(' ', $line); 
                $brand_keywords = ['تایوان', 'دانمارک', 'اصلی', 'سوئد', 'سوید']; 
                $last_word = end($parts); 
                $brand = 'نامشخص'; 
                $name = $line; 
                if (in_array($last_word, $brand_keywords)) { 
                    $brand = $last_word; 
                    array_pop($parts); 
                    $name = implode(' ', $parts); 
                } 
                $result = $wpdb->insert($table_prods, [
                    'name' => $name,
                    'category_id' => $category_id,
                    'brand' => $brand,
                    'car_models' => 'نامشخص',
                    'price' => 0.00, 
                    'description' => '', 
                    'inquiry_interval_days' => max(1, $interval_days), 
                    'last_inquiry_date' => current_time('Y-m-d')
                ]); 
                if ($result === false) { 
                    $error_count++; 
                } else { 
                    $imported_count++; 
                } 
            } 
            if ($imported_count > 0) { 
                echo '<div class="notice notice-success is-dismissible"><p>' . $imported_count . ' کالا با موفقیت وارد شد.</p></div>'; 
            } 
            if ($error_count > 0) { 
                echo '<div class="notice notice-error is-dismissible"><p>' . $error_count . ' کالا به دلیل خطا در دیتابیس وارد نشد. خطای دیتابیس: ' . $wpdb->last_error . '</p></div>'; 
            } 
        }
    }

    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name ASC");
    ?> 
    <div class="wrap">
        <h1>ورود انبوه کالا از لیست</h1>
        <p>در کادر زیر، لیست کالاهای خود را وارد کنید (هر کالا در یک خط جداگانه). سپس دسته‌بندی و تعداد روز پیش‌فرض برای استعلام را مشخص کرده و روی دکمه "ورود کالاها" کلیک کنید.</p>
        <form method="post">
            <?php wp_nonce_field('pis_bulk_import_nonce'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="product_list">لیست کالاها</label></th>
                    <td><textarea name="product_list" id="product_list" rows="15" class="large-text" required></textarea></td>
                </tr>
                <tr>
                    <th scope="row"><label for="category_id">انتخاب دسته‌بندی</label></th>
                    <td>
                        <select name="category_id" id="category_id" required>
                            <option value="">-- یک دسته را انتخاب کنید --</option>
                            <?php foreach ($categories as $cat) : ?>
                            <option value="<?php echo esc_attr($cat->id); ?>"><?php echo esc_html($cat->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="interval_days">استعلام مجدد هر چند روز؟</label></th>
                    <td><input type="number" name="interval_days" id="interval_days" value="5" min="1" class="small-text" required></td>
                </tr>
            </table>
            <?php submit_button('ورود کالاها', 'primary', 'pis_bulk_import'); ?>
        </form>
    </div>
    <?php 
}

function pis_admin_wc_sync_page() { 
    global $wpdb; 
    if (isset($_POST['pis_run_sync']) && check_admin_referer('pis_wc_sync_nonce')) { 
        if (!function_exists('wc_get_products')) { 
            echo '<div class="notice notice-error"><p>ووکامرس فعال نیست.</p></div>'; 
            return; 
        } 
        $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
        $inquiry_products = $wpdb->get_results("SELECT id, name FROM $table_prods WHERE wc_product_id = 0"); 
        $wc_products = wc_get_products(['limit' => -1]); 
        $linked_count = 0; 
        foreach ($inquiry_products as $inquiry_prod) { 
            foreach ($wc_products as $wc_prod) { 
                if (strtolower(trim($inquiry_prod->name)) === strtolower(trim($wc_prod->get_name()))) { 
                    $wpdb->update($table_prods, ['wc_product_id' => $wc_prod->get_id()], ['id' => $inquiry_prod->id]); 
                    $linked_count++; 
                    break; 
                } 
            } 
        } 
        echo '<div class="notice notice-success is-dismissible"><p>' . $linked_count . ' محصول موجود با موفقیت به محصولات ووکامرس متصل شدند.</p></div>'; 
    }
    ?> 
    <div class="wrap">
        <h1>همگام‌سازی محصولات موجود با ووکامرس</h1>
        <p>این ابزار تلاش می‌کند محصولات موجود در لیست استعلام شما را که به ووکامرس متصل نیستند، بر اساس <strong>تشابه کامل نام</strong> به محصولات ووکامرس متصل کند.</p>
        <p><strong>هشدار:</strong> این عملیات را فقط یک بار اجرا کنید.</p>
        <form method="post">
            <?php wp_nonce_field('pis_wc_sync_nonce'); ?>
            <?php submit_button('شروع همگام‌سازی و اتصال محصولات', 'primary', 'pis_run_sync'); ?>
        </form>
    </div>
    <?php 
}

function pis_admin_tickets_page() { 
    global $wpdb; 
    $table_tickets = $wpdb->prefix . 'pis_tickets'; 
    $table_employees = $wpdb->prefix . 'pis_employees'; 
    
    if (isset($_POST['pis_admin_reply']) && isset($_POST['ticket_id']) && check_admin_referer('pis_admin_reply_nonce_' . $_POST['ticket_id'])) { 
        $ticket_id = intval($_POST['ticket_id']); 
        $reply_message = sanitize_textarea_field($_POST['reply_message']); 
        $new_status = sanitize_text_field($_POST['new_status']); 
        if (!empty($reply_message) && $ticket_id > 0) { 
            $original_ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_tickets WHERE id = %d AND parent_id = 0", $ticket_id)); 
            if($original_ticket) { 
                $wpdb->insert($table_tickets, [
                    'employee_id' => $original_ticket->employee_id, 
                    'parent_id' => $ticket_id, 
                    'subject' => 'RE: ' . $original_ticket->subject, 
                    'message' => $reply_message, 
                    'status' => 'admin-reply', 
                    'is_admin_reply' => 1, 
                    'created_at' => current_time('mysql'), 
                    'updated_at' => current_time('mysql')
                ]); 
                $wpdb->update($table_tickets, ['status' => $new_status, 'updated_at' => current_time('mysql')], ['id' => $ticket_id]); 
                echo '<div class="notice notice-success is-dismissible"><p>پاسخ شما ثبت شد.</p></div>'; 
            } 
        } 
    } 
    
    if (isset($_GET['view_ticket']) && isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'pis_view_admin_ticket_'.$_GET['view_ticket'])) { 
        $ticket_id = intval($_GET['view_ticket']); 
        $main_ticket = $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, e.username FROM $table_tickets t JOIN $table_employees e ON t.employee_id = e.id WHERE t.id = %d AND t.parent_id = 0", 
            $ticket_id 
        )); 
        if ($main_ticket) { 
            $replies = $wpdb->get_results($wpdb->prepare(
                "SELECT t.*, e.username FROM $table_tickets t LEFT JOIN $table_employees e ON t.employee_id = e.id WHERE t.parent_id = %d ORDER BY t.created_at ASC", 
                $ticket_id 
            )); 
            ?> 
            <div class="wrap">
                <h1>مشاهده تیکت #<?php echo $ticket_id; ?></h1>
                <p><a href="<?php echo esc_url(admin_url('admin.php?page=pis-tickets-admin')); ?>">&larr; بازگشت به لیست تیکت‌ها</a></p>
                <div style="border: 1px solid #ccc; padding: 15px; margin-bottom: 15px; background: #f9f9f9; border-radius: 4px;">
                    <strong>موضوع:</strong> <?php echo esc_html($main_ticket->subject); ?><br>
                    <strong>ارسال کننده:</strong> <?php echo esc_html($main_ticket->username); ?><br>
                    <strong>تاریخ:</strong> <?php echo esc_html(pis_format_date_to_jalali($main_ticket->created_at)); ?><br>
                    <strong>وضعیت:</strong> <?php echo esc_html($main_ticket->status); ?><br><br>
                    <p><?php echo nl2br(esc_html($main_ticket->message)); ?></p>
                </div>
                <?php foreach ($replies as $reply) : ?>
                <div style="border: 1px solid <?php echo $reply->is_admin_reply ? '#c3e6cb' : '#ddd'; ?>; padding: 15px; margin-bottom: 15px; background: <?php echo $reply->is_admin_reply ? '#d4edda' : '#fff'; ?>; margin-right: <?php echo $reply->is_admin_reply ? '0' : '30px'; ?>; margin-left: <?php echo $reply->is_admin_reply ? '30px' : '0'; ?>; border-radius: 4px;">
                    <strong><?php echo $reply->is_admin_reply ? 'شما (ادمین)' : ($reply->employee_id && $reply->username ? esc_html($reply->username) : 'کارمند'); ?></strong>
                    <span style="color: #666; font-size: 0.9em;">(<?php echo esc_html(pis_format_date_to_jalali($reply->created_at)); ?>)</span><br><br>
                    <p><?php echo nl2br(esc_html($reply->message)); ?></p>
                </div>
                <?php endforeach; ?>
                <hr>
                <h2>ارسال پاسخ</h2>
                <form method="post">
                    <?php wp_nonce_field('pis_admin_reply_nonce_' . $ticket_id); ?>
                    <input type="hidden" name="ticket_id" value="<?php echo $ticket_id; ?>">
                    <p>
                        <label for="reply_message">پاسخ شما:</label><br>
                        <textarea name="reply_message" id="reply_message" rows="5" class="large-text" required></textarea>
                    </p>
                    <p>
                        <label for="new_status">تغییر وضعیت به:</label>
                        <select name="new_status" id="new_status">
                            <option value="admin-reply" <?php selected($main_ticket->status, 'admin-reply'); ?>>پاسخ داده شده توسط ادمین</option>
                            <option value="closed" <?php selected($main_ticket->status, 'closed'); ?>>بسته شده</option>
                            <option value="open" <?php selected($main_ticket->status, 'open'); ?>>باز (در صورت نیاز به پاسخ مجدد کارمند)</option>
                        </select>
                    </p>
                    <?php submit_button('ارسال پاسخ', 'primary', 'pis_admin_reply'); ?>
                </form>
            </div>
            <?php 
        } else { 
            echo '<div class="wrap"><p>تیکت مورد نظر یافت نشد.</p></div>'; 
        } 
        return; 
    } 
    
    $tickets = $wpdb->get_results("
        SELECT t.*, e.username 
        FROM $table_tickets t 
        JOIN $table_employees e ON t.employee_id = e.id 
        WHERE t.parent_id = 0 
        ORDER BY 
            CASE t.status 
                WHEN 'open' THEN 1 
                WHEN 'employee-reply' THEN 2 
                WHEN 'admin-reply' THEN 3 
                WHEN 'closed' THEN 4 
                ELSE 5 
            END ASC, 
            t.updated_at DESC 
    "); 
    ?> 
    <div class="wrap">
        <h1>تیکت‌های ارسال شده توسط پرسنل</h1>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>موضوع</th>
                    <th>ارسال کننده</th>
                    <th>وضعیت</th>
                    <th>آخرین بروزرسانی</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($tickets) : foreach ($tickets as $ticket) : $view_nonce = wp_create_nonce('pis_view_admin_ticket_'.$ticket->id); ?>
                <tr style="<?php echo ($ticket->status == 'open' || $ticket->status == 'employee-reply') ? 'background-color: #fffbe4;' : ''; ?>">
                    <td>#<?php echo $ticket->id; ?></td>
                    <td><?php echo esc_html($ticket->subject); ?></td>
                    <td><?php echo esc_html($ticket->username); ?></td>
                    <td><?php echo esc_html($ticket->status); ?></td>
                    <td><?php echo esc_html(pis_format_date_to_jalali($ticket->updated_at)); ?></td>
                    <td><a href="<?php echo esc_url(add_query_arg(['page' => 'pis-tickets-admin', 'view_ticket' => $ticket->id, '_wpnonce' => $view_nonce])); ?>" class="button">مشاهده / پاسخ</a></td>
                </tr>
                <?php endforeach; else : ?>
                <tr><td colspan="6">هیچ تیکتی یافت نشد.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php 
}

// ===================================================================================
// SECTION 4: EMPLOYEE PANEL (UI ENHANCEMENTS & NONCE FIXES)
// ===================================================================================
add_action('init', 'pis_start_session', 1);
function pis_start_session() { 
    if (!session_id()) { 
        session_start(); 
    } 
}

add_shortcode('employee_panel', 'pis_employee_panel_shortcode');

function pis_render_login_form() {
    $login_error = '';
    if (isset($_POST['pis_login'])) {
        if (!isset($_POST['pis_login_nonce']) || !wp_verify_nonce($_POST['pis_login_nonce'], 'pis_login_action')) { 
            $login_error = '<p style="color:red;">خطای امنیتی. لطفاً صفحه را رفرش کرده و دوباره تلاش کنید.</p>'; 
        } else {
            global $wpdb; 
            $username = sanitize_text_field($_POST['username']); 
            $password = $_POST['password']; 
            $employee = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}pis_employees WHERE username = %s", $username));
            if ($employee && wp_check_password($password, $employee->password, $employee->id)) {
                $_SESSION['pis_employee_loggedin'] = true; 
                $_SESSION['pis_employee_id'] = $employee->id; 
                $_SESSION['pis_employee_username'] = $employee->username;
                $wpdb->insert($wpdb->prefix . 'pis_employee_logs', [
                    'employee_id' => $employee->id, 
                    'action' => 'login', 
                    'log_time' => current_time('mysql')
                ]);
                wp_redirect(get_permalink()); 
                exit;
            } else { 
                $login_error = '<p style="color:red;">نام کاربری یا رمز عبور اشتباه است.</p>'; 
            }
        }
    }
    ob_start(); ?>
    <div class="pis-login-container">
        <div class="pis-login-card">
            <div class="pis-login-header">
                <h2>ورود به پنل استعلام قیمت</h2>
                <p>لطفا اطلاعات حساب کاربری خود را وارد کنید</p>
            </div>
            <?php if($login_error) echo '<div class="pis-error-message">'.wp_kses_post($login_error).'</div>'; ?>
            <form method="post" class="pis-login-form">
                <?php wp_nonce_field('pis_login_action', 'pis_login_nonce'); ?>
                <div class="pis-form-group">
                    <label for="username">نام کاربری:</label>
                    <input type="text" name="username" id="username" required>
                </div>
                <div class="pis-form-group">
                    <label for="password">رمز عبور:</label>
                    <input type="password" name="password" id="password" required>
                </div>
                <button type="submit" name="pis_login" class="pis-login-btn">ورود به سیستم</button>
            </form>
        </div>
    </div>
    <?php return ob_get_clean();
}

function pis_employee_panel_shortcode() {
    if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); } 
    nocache_headers();
    
    if (isset($_GET['action']) && $_GET['action'] == 'logout') { 
        global $wpdb; 
        if (isset($_SESSION['pis_employee_id'])) { 
            $wpdb->insert($wpdb->prefix . 'pis_employee_logs', [
                'employee_id' => $_SESSION['pis_employee_id'], 
                'action' => 'logout', 
                'log_time' => current_time('mysql')
            ]); 
        } 
        session_destroy(); 
        wp_redirect(remove_query_arg(['action', 'section', '_wpnonce', 'filter', 'search_query', 'ticket_id', 'prod_id', 'delete_cat', 'delete_prod', 'inquiry_done'])); 
        exit; 
    }

    if (isset($_SESSION['pis_employee_loggedin']) && $_SESSION['pis_employee_loggedin'] === true) {
        $current_section = isset($_GET['section']) ? sanitize_key($_GET['section']) : 'product_list';
        $db_error_message = pis_handle_employee_form_submissions();
        ob_start();
        ?>
        <style>
            :root {
                --primary: #4361ee;
                --primary-dark: #3a56d4;
                --secondary: #7209b7;
                --success: #4cc9f0;
                --info: #4895ef;
                --warning: #f72585;
                --danger: #e63946;
                --light: #f8f9fa;
                --dark: #212529;
                --gray: #6c757d;
                --gray-light: #e9ecef;
                --white: #ffffff;
                --glass-bg: rgba(255, 255, 255, 0.85);
                --glass-border: rgba(255, 255, 255, 0.2);
                --shadow: 0 8px 32px rgba(0, 0, 0, 0.1);
                --shadow-sm: 0 2px 10px rgba(0, 0, 0, 0.08);
                --radius: 12px;
                --radius-sm: 8px;
                --transition: all 0.3s ease;
            }

            .pis-dashboard-container {
                display: flex;
                gap: 25px;
                font-family: 'Vazirmatn', 'IRANYekan', 'Segoe UI', Tahoma, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                padding: 20px;
                color: var(--dark);
            }

            .pis-sidebar {
                width: 280px;
                background: var(--glass-bg);
                backdrop-filter: blur(10px);
                border-radius: var(--radius);
                padding: 25px 20px;
                box-shadow: var(--shadow);
                border: 1px solid var(--glass-border);
                align-self: flex-start;
            }

            .pis-sidebar-header {
                text-align: center;
                margin-bottom: 30px;
                padding-bottom: 20px;
                border-bottom: 1px solid var(--gray-light);
            }

            .pis-sidebar-header h3 {
                margin: 0 0 5px 0;
                font-size: 1.4em;
                color: var(--primary);
                font-weight: 700;
            }

            .pis-sidebar-header p {
                margin: 0;
                color: var(--gray);
                font-size: 0.9em;
            }

            .pis-sidebar-nav {
                list-style: none;
                padding: 0;
                margin: 0;
            }

            .pis-sidebar-nav li {
                margin-bottom: 8px;
            }

            .pis-sidebar-nav a {
                display: flex;
                align-items: center;
                padding: 12px 16px;
                text-decoration: none;
                color: var(--dark);
                border-radius: var(--radius-sm);
                transition: var(--transition);
                font-weight: 500;
            }

            .pis-sidebar-nav a:hover {
                background: rgba(67, 97, 238, 0.1);
                color: var(--primary);
                transform: translateX(5px);
            }

            .pis-sidebar-nav li.active a {
                background: var(--primary);
                color: var(--white);
                box-shadow: var(--shadow-sm);
            }

            .pis-logout-link {
                display: flex;
                align-items: center;
                justify-content: center;
                margin-top: 30px;
                background: rgba(230, 57, 70, 0.1);
                border: 1px solid rgba(230, 57, 70, 0.2);
                padding: 12px;
                border-radius: var(--radius-sm);
                color: var(--danger);
                font-weight: 600;
                text-decoration: none;
                transition: var(--transition);
            }

            .pis-logout-link:hover {
                background: var(--danger);
                color: var(--white);
                transform: translateY(-2px);
            }

            .pis-main-content {
                flex: 1;
            }

            .pis-section {
                background: var(--glass-bg);
                backdrop-filter: blur(10px);
                border-radius: var(--radius);
                padding: 30px;
                margin-bottom: 25px;
                box-shadow: var(--shadow);
                border: 1px solid var(--glass-border);
            }

            .pis-section-header {
                margin-bottom: 25px;
                padding-bottom: 15px;
                border-bottom: 1px solid var(--gray-light);
            }

            .pis-section-header h3 {
                margin: 0;
                font-size: 1.5em;
                color: var(--primary);
                font-weight: 700;
            }

            .pis-form-group {
                margin-bottom: 20px;
            }

            .pis-form-group label {
                display: block;
                margin-bottom: 8px;
                font-weight: 600;
                color: var(--dark);
            }

            .pis-form-group input,
            .pis-form-group select,
            .pis-form-group textarea {
                width: 100%;
                padding: 12px 15px;
                border: 1px solid var(--gray-light);
                border-radius: var(--radius-sm);
                background: var(--white);
                transition: var(--transition);
                font-family: inherit;
                box-sizing: border-box;
            }

            .pis-form-group input:focus,
            .pis-form-group select:focus,
            .pis-form-group textarea:focus {
                border-color: var(--primary);
                box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.1);
                outline: none;
            }

            .pis-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 12px 24px;
                border: none;
                border-radius: var(--radius-sm);
                font-weight: 600;
                text-decoration: none;
                cursor: pointer;
                transition: var(--transition);
                font-family: inherit;
                font-size: 14px;
            }

            .pis-btn-primary {
                background: var(--primary);
                color: var(--white);
            }

            .pis-btn-primary:hover {
                background: var(--primary-dark);
                transform: translateY(-2px);
                box-shadow: var(--shadow-sm);
            }

            .pis-btn-success {
                background: var(--success);
                color: var(--white);
            }

            .pis-btn-success:hover {
                background: #3ab0d5;
                transform: translateY(-2px);
            }

            .pis-btn-danger {
                background: var(--danger);
                color: var(--white);
            }

            .pis-btn-danger:hover {
                background: #c1121f;
                transform: translateY(-2px);
            }

            .pis-btn-sm {
                padding: 8px 16px;
                font-size: 13px;
            }

            .pis-table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 20px;
                background: var(--white);
                border-radius: var(--radius);
                overflow: hidden;
                box-shadow: var(--shadow-sm);
            }

            .pis-table th {
                background: var(--primary);
                color: var(--white);
                padding: 15px;
                text-align: right;
                font-weight: 600;
                border-bottom: 1px solid var(--primary-dark);
            }

            .pis-table td {
                padding: 15px;
                text-align: right;
                border-bottom: 1px solid var(--gray-light);
                vertical-align: middle;
            }

            .pis-table tbody tr:hover {
                background: rgba(67, 97, 238, 0.05);
            }

            .pis-overdue {
                background: rgba(230, 57, 70, 0.05) !important;
                border-right: 3px solid var(--danger);
            }

            .pis-login-container {
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                padding: 20px;
            }

            .pis-login-card {
                background: var(--glass-bg);
                backdrop-filter: blur(10px);
                border-radius: var(--radius);
                padding: 40px;
                box-shadow: var(--shadow);
                border: 1px solid var(--glass-border);
                width: 100%;
                max-width: 400px;
            }

            .pis-login-header {
                text-align: center;
                margin-bottom: 30px;
            }

            .pis-login-header h2 {
                margin: 0 0 10px 0;
                color: var(--primary);
                font-weight: 700;
            }

            .pis-login-header p {
                margin: 0;
                color: var(--gray);
            }

            .pis-login-btn {
                width: 100%;
                padding: 14px;
                background: var(--primary);
                color: var(--white);
                border: none;
                border-radius: var(--radius-sm);
                font-weight: 600;
                font-size: 16px;
                cursor: pointer;
                transition: var(--transition);
                margin-top: 10px;
            }

            .pis-login-btn:hover {
                background: var(--primary-dark);
                transform: translateY(-2px);
            }

            .pis-error-message {
                background: rgba(230, 57, 70, 0.1);
                border: 1px solid rgba(230, 57, 70, 0.2);
                color: var(--danger);
                padding: 12px 15px;
                border-radius: var(--radius-sm);
                margin-bottom: 20px;
                text-align: center;
            }

            .pis-success-message {
                background: rgba(76, 201, 240, 0.1);
                border: 1px solid rgba(76, 201, 240, 0.2);
                color: var(--success);
                padding: 12px 15px;
                border-radius: var(--radius-sm);
                margin-bottom: 20px;
                text-align: center;
            }

            .pis-filter-box {
                background: var(--white);
                border-radius: var(--radius);
                padding: 20px;
                margin-bottom: 25px;
                box-shadow: var(--shadow-sm);
                border: 1px solid var(--gray-light);
            }

            .pis-filters {
                display: flex;
                flex-wrap: wrap;
                gap: 15px;
                align-items: flex-end;
            }

            .pis-filters form {
                margin: 0;
                display: flex;
                align-items: flex-end;
                gap: 10px;
            }

            .pis-filters label {
                margin-left: 5px;
                font-weight: 600;
            }

            .pis-filters input[type=search],
            .pis-filters select {
                width: auto;
                margin: 0;
            }

            .pis-filters input[type=search] {
                min-width: 250px;
            }

            .pis-filters select {
                min-width: 200px;
            }

            .pis-bulk-actions {
                margin-bottom: 15px;
                display: flex;
                gap: 10px;
                align-items: center;
            }

            .pis-bulk-actions select {
                width: auto;
                margin: 0;
            }

            .pis-form-inline {
                display: flex;
                align-items: center;
                gap: 5px;
                margin-top: 8px;
            }

            .pis-form-inline input[type=number] {
                width: 90px;
                padding: 6px 8px;
            }

            .pis-inline-edit-form {
                display: flex;
                gap: 5px;
                align-items: center;
                flex-wrap: nowrap;
            }

            .pis-inline-edit-form input[type=number] {
                width: 60px !important;
                padding: 6px 8px;
            }

            .pis-inline-edit-form input[type=submit] {
                padding: 5px 10px;
                font-size: 12px;
                white-space: nowrap;
            }

            .pis-actions-col {
                display: flex;
                flex-direction: column;
                gap: 10px;
                align-items: flex-start;
                white-space: nowrap;
            }

            .pis-checkbox {
                width: 18px;
                height: 18px;
                accent-color: var(--primary);
            }

            @media (max-width: 768px) {
                .pis-dashboard-container {
                    flex-direction: column;
                    padding: 10px;
                }
                
                .pis-sidebar {
                    width: 100%;
                    margin-bottom: 20px;
                }
                
                .pis-filters {
                    flex-direction: column;
                    align-items: stretch;
                }
                
                .pis-filters input[type=search],
                .pis-filters select {
                    width: 100%;
                }
            }
        </style>
        <div class="pis-dashboard-container">
            <div class="pis-sidebar">
                <div class="pis-sidebar-header">
                    <h3>پنل استعلام قیمت</h3>
                    <p>به سیستم مدیریت قیمت خوش آمدید</p>
                </div>
                <ul class="pis-sidebar-nav">
                    <li class="<?php echo ($current_section === 'product_list') ? 'active' : ''; ?>">
                        <a href="<?php echo esc_url(add_query_arg('section', 'product_list')); ?>">لیست کالاها</a>
                    </li>
                    <li class="<?php echo ($current_section === 'add_product') ? 'active' : ''; ?>">
                        <a href="<?php echo esc_url(add_query_arg('section', 'add_product')); ?>">افزودن کالا</a>
                    </li>
                    <li class="<?php echo ($current_section === 'categories') ? 'active' : ''; ?>">
                        <a href="<?php echo esc_url(add_query_arg('section', 'categories')); ?>">مدیریت دسته‌بندی</a>
                    </li>
                    <li class="<?php echo ($current_section === 'tickets' || $current_section === 'view_ticket') ? 'active' : ''; ?>">
                        <a href="<?php echo esc_url(add_query_arg('section', 'tickets')); ?>">تیکت‌ها</a>
                    </li>
                </ul>
                <a href="<?php echo esc_url(wp_logout_url(get_permalink())); ?>" class="pis-logout-link">خروج از سیستم</a>
            </div>
            <div class="pis-main-content">
                <?php if (!empty($db_error_message)) : ?>
                    <div class="pis-error-message"><?php echo esc_html($db_error_message); ?></div>
                <?php endif; ?>
                <?php
                switch ($current_section) {
                    case 'add_product': echo pis_render_add_product_section(); break;
                    case 'categories': echo pis_render_categories_section(); break;
                    case 'tickets': echo pis_render_tickets_section(); break;
                    case 'view_ticket': echo isset($_GET['ticket_id']) ? pis_render_view_ticket_section(intval($_GET['ticket_id'])) : pis_render_tickets_section(); break;
                    case 'edit_product': echo isset($_GET['prod_id']) ? pis_render_edit_product_form(intval($_GET['prod_id'])) : pis_render_product_list_section(); break;
                    case 'product_list': default: echo pis_render_product_list_section(); break;
                }
                ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    } else {
        return pis_render_login_form();
    }
}

function pis_handle_employee_form_submissions() {
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $table_tickets = $wpdb->prefix . 'pis_tickets'; 
    $db_error_message = ''; 
    $current_employee_id = isset($_SESSION['pis_employee_id']) ? intval($_SESSION['pis_employee_id']) : 0;
    $base_page_url = get_permalink();
    $current_section = isset($_GET['section']) ? sanitize_key($_GET['section']) : 'product_list';

    // افزودن دسته بندی
    if(isset($_POST['add_category']) && !empty($_POST['category_name'])){
        if (isset($_POST['pis_add_category_nonce']) && wp_verify_nonce($_POST['pis_add_category_nonce'], 'pis_add_category_nonce')) {
            $result = $wpdb->insert($table_cats, ['name' => sanitize_text_field($_POST['category_name'])]);
            if ($result === false) {
                $db_error_message = 'خطا در افزودن دسته‌بندی: ' . $wpdb->last_error;
            } else {
                echo '<div class="pis-success-message">دسته‌بندی با موفقیت اضافه شد.</div>';
            }
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر)';
        }
    }

    // افزودن کالا
    if(isset($_POST['add_product'])){
        if (isset($_POST['pis_add_product_nonce']) && wp_verify_nonce($_POST['pis_add_product_nonce'], 'pis_add_product_nonce')) {
            $product_data = [
                'name' => sanitize_text_field($_POST['product_name']),
                'category_id' => intval($_POST['product_category']),
                'brand' => sanitize_text_field($_POST['product_brand']),
                'car_models' => sanitize_textarea_field($_POST['car_models']),
                'price' => floatval($_POST['product_price']),
                'is_dollar' => isset($_POST['is_dollar']) ? 1 : 0,
                'description' => sanitize_textarea_field($_POST['product_description']),
                'inquiry_interval_days' => max(1, intval($_POST['inquiry_days'])),
                'last_inquiry_date' => current_time('Y-m-d')
            ];
            
            $result = $wpdb->insert($table_prods, $product_data);
            if ($result === false) {
                $db_error_message = 'کالا به دلیل خطا در دیتابیس اضافه نشد: ' . $wpdb->last_error;
            } else {
                $new_inquiry_id = $wpdb->insert_id;
                if (isset($_POST['link_to_wc']) && $_POST['link_to_wc'] == '1' && function_exists('wc_create_product')) {
                    try {
                        $product = new WC_Product_Simple();
                        $product->set_name($product_data['name']);
                        $product->set_status('draft');
                        $product->set_regular_price($product_data['price']);
                        $product->set_price($product_data['price']);
                        $product->set_short_description($product_data['description']);
                        $new_post_id = $product->save();
                        if ($new_post_id > 0) {
                            $wpdb->update($table_prods, ['wc_product_id' => $new_post_id], ['id' => $new_inquiry_id]);
                        } else {
                            $db_error_message = 'کالا اضافه شد اما در ایجاد پیش‌نویس ووکامرس خطا رخ داد.';
                        }
                    } catch (Exception $e) {
                        $db_error_message = 'خطا در ایجاد محصول ووکامرس: ' . $e->getMessage();
                    }
                }
                if(empty($db_error_message)) {
                    echo '<div class="pis-success-message">کالا با موفقیت اضافه شد.</div>';
                }
            }
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر)';
        }
    }

    // ارسال تیکت جدید
    if (isset($_POST['pis_new_ticket'])) {
        if (isset($_POST['pis_new_ticket_nonce']) && wp_verify_nonce($_POST['pis_new_ticket_nonce'], 'pis_new_ticket_nonce')) {
            $subject = sanitize_text_field($_POST['ticket_subject']);
            $message = sanitize_textarea_field($_POST['ticket_message']);
            
            if (!empty($subject) && !empty($message) && $current_employee_id > 0) {
                $insert_result = $wpdb->insert($table_tickets, [
                    'employee_id' => $current_employee_id,
                    'parent_id' => 0,
                    'subject' => $subject,
                    'message' => $message,
                    'status' => 'open',
                    'is_admin_reply'=> 0,
                    'created_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql')
                ]);
                
                if ($insert_result) {
                    echo '<div class="pis-success-message">تیکت با موفقیت ارسال شد.</div>';
                } else {
                    $db_error_message = "خطا در ارسال تیکت: " . $wpdb->last_error;
                }
            } else {
                $db_error_message = "لطفاً موضوع و پیام تیکت را وارد کنید.";
            }
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر)';
        }
    }

    // ============ FIXED: PRODUCT LIST ACTIONS ============

    // عملیات دسته‌جمعی
    if (isset($_POST['bulk_action_apply']) && isset($_POST['pis_bulk_action_nonce']) && wp_verify_nonce($_POST['pis_bulk_action_nonce'], 'pis_bulk_action_nonce')) {
        $bulk_action = sanitize_text_field($_POST['bulk_action']);
        $product_ids = isset($_POST['product_ids']) ? array_map('intval', $_POST['product_ids']) : [];
        
        if (!empty($product_ids) && !empty($bulk_action)) {
            if ($bulk_action === 'inquiry_done') {
                foreach ($product_ids as $product_id) {
                    $wpdb->update($table_prods, ['last_inquiry_date' => current_time('Y-m-d')], ['id' => $product_id]);
                }
                echo '<div class="pis-success-message">تعداد ' . count($product_ids) . ' کالا به عنوان استعلام شده علامت زده شد.</div>';
            } elseif ($bulk_action === 'delete') {
                foreach ($product_ids as $product_id) {
                    $wpdb->delete($table_prods, ['id' => $product_id]);
                }
                echo '<div class="pis-success-message">تعداد ' . count($product_ids) . ' کالا حذف شد.</div>';
            }
        } else {
            echo '<div class="pis-error-message">لطفاً حداقل یک کالا را انتخاب کنید.</div>';
        }
    }

    // بروزرسانی قیمت
    if (isset($_POST['update_price']) && isset($_POST['product_id'])) {
        $nonce_name = 'pis_update_price_nonce_' . $_POST['product_id'];
        if (isset($_POST[$nonce_name]) && wp_verify_nonce($_POST[$nonce_name], $nonce_name)) {
            $product_id = intval($_POST['product_id']);
            $new_price = floatval($_POST['new_price']);
            
            $product_data = $wpdb->get_row($wpdb->prepare("SELECT name FROM $table_prods WHERE id = %d", $product_id));
            if ($product_data) {
                $wpdb->update($table_prods, ['price' => $new_price, 'last_inquiry_date' => current_time('Y-m-d')], ['id' => $product_id]);
                pis_sync_inquiry_update_to_wc($product_id, $product_data->name, $new_price);
                echo '<div class="pis-success-message">قیمت کالا بروزرسانی شد.</div>';
            }
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای بروزرسانی قیمت.';
        }
    }

    // بروزرسانی بازه استعلام
    if (isset($_POST['update_interval']) && isset($_POST['product_id'])) {
        $nonce_name = 'pis_inline_interval_nonce_' . $_POST['product_id'];
        if (isset($_POST[$nonce_name]) && wp_verify_nonce($_POST[$nonce_name], $nonce_name)) {
            $product_id = intval($_POST['product_id']);
            $interval_days = max(1, intval($_POST['interval_days']));
            $wpdb->update($table_prods, ['inquiry_interval_days' => $interval_days], ['id' => $product_id]);
            echo '<div class="pis-success-message">بازه استعلام بروزرسانی شد.</div>';
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای بروزرسانی بازه استعلام.';
        }
    }

    // ویرایش کامل کالا
    if (isset($_POST['edit_product']) && isset($_POST['product_id'])) {
        $nonce_name = 'pis_edit_product_nonce_' . $_POST['product_id'];
        if (isset($_POST[$nonce_name]) && wp_verify_nonce($_POST[$nonce_name], $nonce_name)) {
            $product_id = intval($_POST['product_id']);
            $product_data = [
                'name' => sanitize_text_field($_POST['product_name']),
                'category_id' => intval($_POST['product_category']),
                'brand' => sanitize_text_field($_POST['product_brand']),
                'car_models' => sanitize_textarea_field($_POST['car_models']),
                'price' => floatval($_POST['product_price']),
                'is_dollar' => isset($_POST['is_dollar']) ? 1 : 0,
                'description' => sanitize_textarea_field($_POST['product_description']),
                'inquiry_interval_days' => max(1, intval($_POST['inquiry_days']))
            ];
            
            $old_product_data = $wpdb->get_row($wpdb->prepare("SELECT name, price FROM $table_prods WHERE id = %d", $product_id));
            
            $result = $wpdb->update($table_prods, $product_data, ['id' => $product_id]);
            if ($result !== false) {
                // همگام‌سازی با ووکامرس در صورت تغییر نام یا قیمت
                if ($old_product_data && ($old_product_data->name !== $product_data['name'] || $old_product_data->price != $product_data['price'])) {
                    pis_sync_inquiry_update_to_wc($product_id, $product_data['name'], $product_data['price']);
                }
                echo '<div class="pis-success-message">کالا با موفقیت ویرایش شد.</div>';
            } else {
                $db_error_message = 'خطا در ویرایش کالا: ' . $wpdb->last_error;
            }
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای ویرایش کالا.';
        }
    }

    // استعلام تک‌تک کالاها
    if (isset($_GET['inquiry_done']) && isset($_GET['_wpnonce'])) {
        $product_id = intval($_GET['inquiry_done']);
        if (wp_verify_nonce($_GET['_wpnonce'], 'pis_inquiry_done_' . $product_id)) {
            $wpdb->update($table_prods, ['last_inquiry_date' => current_time('Y-m-d')], ['id' => $product_id]);
            echo '<div class="pis-success-message">کالا به عنوان استعلام شده علامت زده شد.</div>';
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای علامت زدن استعلام.';
        }
    }

    // حذف تک‌تک کالاها
    if (isset($_GET['delete_prod']) && isset($_GET['_wpnonce'])) {
        $product_id = intval($_GET['delete_prod']);
        if (wp_verify_nonce($_GET['_wpnonce'], 'pis_delete_prod_' . $product_id)) {
            $wpdb->delete($table_prods, ['id' => $product_id]);
            echo '<div class="pis-success-message">کالا حذف شد.</div>';
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای حذف کالا.';
        }
    }

    // حذف دسته‌بندی
    if (isset($_GET['delete_cat']) && isset($_GET['_wpnonce'])) {
        $category_id = intval($_GET['delete_cat']);
        if (wp_verify_nonce($_GET['_wpnonce'], 'pis_delete_cat_' . $category_id)) {
            // ابتدا کالاهای این دسته را به دسته‌ی پیش‌فرض منتقل می‌کنیم
            $default_category = $wpdb->get_var("SELECT id FROM $table_cats ORDER BY id ASC LIMIT 1");
            if ($default_category && $default_category != $category_id) {
                $wpdb->update($table_prods, ['category_id' => $default_category], ['category_id' => $category_id]);
            }
            $wpdb->delete($table_cats, ['id' => $category_id]);
            echo '<div class="pis-success-message">دسته‌بندی حذف شد.</div>';
        } else {
            $db_error_message = 'خطای امنیتی (Nonce نامعتبر) برای حذف دسته‌بندی.';
        }
    }

    return $db_error_message;
}

function pis_render_categories_section() { 
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name"); 
    $category_counts_raw = $wpdb->get_results("SELECT category_id, COUNT(id) as count FROM $table_prods GROUP BY category_id", OBJECT_K); 
    $category_counts = $category_counts_raw ? array_map(function($val) { return $val->count; }, $category_counts_raw) : []; 
    ob_start(); 
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>مدیریت دسته‌بندی‌ها</h3>
        </div>
        <form method="post">
            <?php wp_nonce_field('pis_add_category_nonce', 'pis_add_category_nonce'); ?>
            <div class="pis-form-group">
                <label for="cat_name_input">نام دسته جدید:</label>
                <input type="text" id="cat_name_input" name="category_name" placeholder="نام دسته‌بندی" required>
            </div>
            <button type="submit" name="add_category" class="pis-btn pis-btn-primary">افزودن دسته</button>
        </form>
        
        <table class="pis-table">
            <thead>
                <tr>
                    <th>نام دسته‌بندی</th>
                    <th>تعداد کالا</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($categories) : foreach ($categories as $cat): $count = isset($category_counts[$cat->id]) ? $category_counts[$cat->id] : 0; $delete_nonce = wp_create_nonce('pis_delete_cat_' . $cat->id); ?>
                <tr>
                    <td><?php echo esc_html($cat->name); ?></td>
                    <td><?php echo $count; ?></td>
                    <td>
                        <a href="<?php echo esc_url(add_query_arg(['section' => 'categories', 'delete_cat' => $cat->id, '_wpnonce' => $delete_nonce])); ?>" class="pis-btn pis-btn-danger pis-btn-sm" onclick="return confirm('آیا مطمئن هستید؟ کالاهای این دسته بدون دسته‌بندی خواهند شد.')">حذف</a>
                    </td>
                </tr>
                <?php endforeach; else: ?>
                <tr>
                    <td colspan="3" style="text-align: center;">هیچ دسته‌بندی یافت نشد.</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div> 
    <?php 
    return ob_get_clean(); 
}

function pis_render_add_product_section() { 
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name"); 
    ob_start(); 
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>افزودن کالای جدید</h3>
        </div>
        <form method="post">
            <?php wp_nonce_field('pis_add_product_nonce', 'pis_add_product_nonce'); ?>
            <div class="pis-form-group">
                <label>نام کالا:</label>
                <input type="text" name="product_name" required>
            </div>
            <div class="pis-form-group">
                <label>دسته بندی:</label>
                <select name="product_category" required>
                    <?php if ($categories) { foreach($categories as $cat) echo "<option value='{$cat->id}'>".esc_html($cat->name)."</option>"; } else { echo "<option value='0'>بدون دسته‌بندی</option>"; } ?>
                </select>
            </div>
            <div class="pis-form-group">
                <label>برند:</label>
                <input type="text" name="product_brand" required>
            </div>
            <div class="pis-form-group">
                <label>مدل ماشین‌ها:</label>
                <textarea name="car_models"></textarea>
            </div>
            <div class="pis-form-group">
                <label>قیمت:</label>
                <input type="number" step="any" name="product_price" required>
            </div>
             <div class="pis-form-group">
                <label><input type="checkbox" name="is_dollar" value="1"> قیمت به دلار می‌باشد</label>
            </div>
            <div class="pis-form-group">
                <label>توضیحات (اختیاری):</label>
                <textarea name="product_description"></textarea>
            </div>
            <div class="pis-form-group">
                <label>استعلام مجدد هر چند روز؟</label>
                <input type="number" name="inquiry_days" value="7" min="1" required>
            </div>
            <div class="pis-form-group">
                <label><input type="checkbox" name="link_to_wc" value="1"> ایجاد پیش‌نویس در ووکامرس</label>
            </div>
            <button type="submit" name="add_product" class="pis-btn pis-btn-primary">افزودن کالا</button>
        </form>
    </div> 
    <?php 
    return ob_get_clean(); 
}

function pis_render_tickets_section() { 
    global $wpdb; 
    $table_tickets = $wpdb->prefix . 'pis_tickets'; 
    $current_employee_id = isset($_SESSION['pis_employee_id']) ? intval($_SESSION['pis_employee_id']) : 0; 
    $tickets = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table_tickets WHERE employee_id = %d AND parent_id = 0 ORDER BY updated_at DESC", $current_employee_id)); 
    ob_start(); 
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>تیکت‌های شما</h3>
        </div>
        <table class="pis-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>موضوع</th>
                    <th>وضعیت</th>
                    <th>آخرین بروزرسانی</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($tickets) : foreach ($tickets as $ticket): ?>
                <tr>
                    <td>#<?php echo $ticket->id; ?></td>
                    <td><?php echo esc_html($ticket->subject); ?></td>
                    <td><?php echo esc_html($ticket->status); ?></td>
                    <td><?php echo esc_html(pis_format_date_to_jalali($ticket->updated_at)); ?></td>
                    <td>
                        <a href="<?php echo esc_url(add_query_arg(['section' => 'view_ticket', 'ticket_id' => $ticket->id])); ?>" class="pis-btn pis-btn-primary pis-btn-sm">مشاهده</a>
                    </td>
                </tr>
                <?php endforeach; else: ?>
                <tr>
                    <td colspan="5" style="text-align: center;">شما هیچ تیکتی ارسال نکرده‌اید.</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>ارسال تیکت جدید</h3>
        </div>
        <form method="post">
            <?php wp_nonce_field('pis_new_ticket_nonce', 'pis_new_ticket_nonce'); ?>
            <div class="pis-form-group">
                <label for="ticket_subject">موضوع:</label>
                <input type="text" id="ticket_subject" name="ticket_subject" required>
            </div>
            <div class="pis-form-group">
                <label for="ticket_message">پیام:</label>
                <textarea id="ticket_message" name="ticket_message" rows="5" required></textarea>
            </div>
            <button type="submit" name="pis_new_ticket" class="pis-btn pis-btn-primary">ارسال تیکت</button>
        </form>
    </div> 
    <?php 
    return ob_get_clean(); 
}

function pis_render_view_ticket_section($ticket_id) { 
    global $wpdb; 
    $table_tickets = $wpdb->prefix . 'pis_tickets'; 
    $current_employee_id = isset($_SESSION['pis_employee_id']) ? intval($_SESSION['pis_employee_id']) : 0; 
    $main_ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_tickets WHERE id = %d AND parent_id = 0 AND employee_id = %d", $ticket_id, $current_employee_id)); 
    if (!$main_ticket) { 
        return '<div class="pis-error-message">تیکت یافت نشد یا شما اجازه دسترسی به آن را ندارید.</div>' . pis_render_tickets_section(); 
    } 
    $replies = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table_tickets WHERE parent_id = %d ORDER BY created_at ASC", $ticket_id)); 
    ob_start(); 
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>مشاهده تیکت #<?php echo $ticket_id; ?></h3>
        </div>
        <p><a href="<?php echo esc_url(add_query_arg('section', 'tickets')); ?>" class="pis-btn">بازگشت به لیست تیکت‌ها</a></p>
        <div class="pis-ticket-message">
            <div class="meta">
                <strong>موضوع:</strong> <?php echo esc_html($main_ticket->subject); ?><br>
                <strong>شما</strong> در <?php echo esc_html(pis_format_date_to_jalali($main_ticket->created_at)); ?> | وضعیت: <?php echo esc_html($main_ticket->status); ?>
            </div>
            <p><?php echo nl2br(esc_html($main_ticket->message)); ?></p>
        </div>
        <?php foreach ($replies as $reply) : ?>
        <div class="pis-ticket-message <?php echo $reply->is_admin_reply ? 'admin-reply' : ''; ?>">
            <div class="meta">
                <strong><?php echo $reply->is_admin_reply ? 'پشتیبانی' : 'شما'; ?></strong> در <?php echo esc_html(pis_format_date_to_jalali($reply->created_at)); ?>
            </div>
            <p><?php echo nl2br(esc_html($reply->message)); ?></p>
        </div>
        <?php endforeach; ?>
        <?php if ($main_ticket->status !== 'closed'): ?>
        <hr>
        <h4>ارسال پاسخ</h4>
        <form method="post">
            <?php wp_nonce_field('pis_employee_reply_nonce_' . $ticket_id, 'pis_employee_reply_nonce_' . $ticket_id); ?>
            <input type="hidden" name="ticket_id" value="<?php echo $ticket_id; ?>">
            <div class="pis-form-group">
                <label for="reply_message">پاسخ شما:</label>
                <textarea id="reply_message" name="reply_message" rows="5" required></textarea>
            </div>
            <button type="submit" name="pis_employee_reply" class="pis-btn pis-btn-primary">ارسال پاسخ</button>
        </form>
        <?php else: ?>
        <p><em>این تیکت بسته شده است. برای ادامه، لطفاً یک تیکت جدید ارسال کنید.</em></p>
        <?php endif; ?>
    </div> 
    <?php 
    return ob_get_clean(); 
}

function pis_render_edit_product_form($product_id) { 
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 

    $product = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_prods WHERE id = %d", $product_id));
    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name");

    if (!$product) {
        return '<div class="pis-error-message">کالای مورد نظر یافت نشد.</div>' . pis_render_product_list_section();
    }

    ob_start();
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>ویرایش کالای: <?php echo esc_html($product->name); ?> (#<?php echo $product->id; ?>)</h3>
        </div>
        <p><a href="<?php echo esc_url(add_query_arg('section', 'product_list')); ?>" class="pis-btn">بازگشت به لیست کالاها</a></p>
        <form method="post">
            <?php wp_nonce_field('pis_edit_product_nonce_' . $product->id, 'pis_edit_product_nonce_' . $product->id); ?>
            <input type="hidden" name="product_id" value="<?php echo $product->id; ?>">
            
            <div class="pis-form-group">
                <label>نام کالا:</label>
                <input type="text" name="product_name" value="<?php echo esc_attr($product->name); ?>" required>
            </div>
            
            <div class="pis-form-group">
                <label>دسته بندی:</label>
                <select name="product_category" required>
                    <?php if ($categories) { 
                        foreach($categories as $cat) {
                            echo "<option value='{$cat->id}' " . selected($product->category_id, $cat->id, false) . ">".esc_html($cat->name)."</option>";
                        }
                    } else { 
                        echo "<option value='0'>بدون دسته‌بندی</option>"; 
                    } ?>
                </select>
            </div>
            
            <div class="pis-form-group">
                <label>برند:</label>
                <input type="text" name="product_brand" value="<?php echo esc_attr($product->brand); ?>" required>
            </div>
            
            <div class="pis-form-group">
                <label>مدل ماشین‌ها:</label>
                <textarea name="car_models"><?php echo esc_textarea($product->car_models); ?></textarea>
            </div>
            
            <div class="pis-form-group">
                <label>قیمت فعلی:</label>
                <input type="number" step="any" name="product_price" value="<?php echo esc_attr($product->price); ?>" required>
            </div>
            <div class="pis-form-group">
                <label><input type="checkbox" name="is_dollar" value="1" <?php checked($product->is_dollar, 1); ?>> قیمت به دلار می‌باشد</label>
            </div>
            
            <div class="pis-form-group">
                <label>توضیحات (اختیاری):</label>
                <textarea name="product_description"><?php echo esc_textarea($product->description); ?></textarea>
            </div>
            
            <div class="pis-form-group">
                <label>استعلام مجدد هر چند روز؟</label>
                <input type="number" name="inquiry_days" value="<?php echo esc_attr($product->inquiry_interval_days); ?>" min="1" required>
            </div>
            
            <button type="submit" name="edit_product" class="pis-btn pis-btn-primary">ذخیره تغییرات</button>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

function pis_render_product_list_section() { 
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name"); 
    $total_count = $wpdb->get_var("SELECT COUNT(*) FROM $table_prods"); 
    $wc_count = $wpdb->get_var("SELECT COUNT(*) FROM $table_prods WHERE wc_product_id > 0"); 
    $overdue_count_sql = $wpdb->prepare("SELECT COUNT(*) FROM $table_prods WHERE DATE_ADD(last_inquiry_date, INTERVAL inquiry_interval_days DAY) < %s", current_time('Y-m-d')); 
    $overdue_count = $wpdb->get_var($overdue_count_sql); 
    $category_counts_raw = $wpdb->get_results("SELECT category_id, COUNT(id) as count FROM $table_prods GROUP BY category_id", OBJECT_K); 
    $category_counts = $category_counts_raw ? array_map(function($val) { return $val->count; }, $category_counts_raw) : []; 
    $selected_filter = isset($_GET['filter']) ? $_GET['filter'] : 'all'; 
    $search_query = isset($_GET['search_query']) ? sanitize_text_field(stripslashes($_GET['search_query'])) : ''; 
    $sql = "SELECT p.*, c.name as category_name FROM $table_prods p LEFT JOIN $table_cats c ON p.category_id = c.id WHERE 1=1"; 
    if (!empty($search_query)) { $sql .= $wpdb->prepare(" AND (p.name LIKE %s OR p.brand LIKE %s)", '%' . $wpdb->esc_like($search_query) . '%', '%' . $wpdb->esc_like($search_query) . '%'); } 
    if (is_numeric($selected_filter) && $selected_filter > 0) { $sql .= $wpdb->prepare(" AND p.category_id = %d", $selected_filter); } 
    elseif ($selected_filter === 'wc_linked') { $sql .= " AND p.wc_product_id > 0"; } 
    elseif ($selected_filter === 'overdue') { $sql .= $wpdb->prepare(" AND DATE_ADD(p.last_inquiry_date, INTERVAL p.inquiry_interval_days DAY) < %s", current_time('Y-m-d')); } 
    $sql .= " ORDER BY p.id DESC"; 
    $products = $wpdb->get_results($sql); 
    ob_start(); 
    ?> 
    <div class="pis-section">
        <div class="pis-section-header">
            <h3>لیست کالاها</h3>
        </div>
        
        <div class="pis-filter-box">
            <div class="pis-filters">
                <form method="get" class="pis-search-form">
                    <input type="hidden" name="section" value="product_list">
                    <p style="margin: 0; display: flex; align-items: flex-end; gap: 10px;">
                        <label for="search_input">جستجوی کالا:</label>
                        <input type="search" name="search_query" id="search_input" placeholder="نام یا برند..." value="<?php echo esc_attr($search_query); ?>">
                        <input type="submit" value="جستجو" class="button">
                    </p>
                </form>
                <form method="get" class="pis-filter-form">
                    <input type="hidden" name="section" value="product_list">
                    <p style="margin: 0; display: flex; align-items: flex-end;">
                        <?php if (!empty($search_query)) { echo '<input type="hidden" name="search_query" value="' . esc_attr($search_query) . '">'; } ?>
                        <label for="filter_select">فیلتر نمایش:</label>
                        <select id="filter_select" name="filter" onchange="this.form.submit()">
                            <option value="all" <?php selected($selected_filter, 'all'); ?>>همه کالاها (<?php echo $total_count; ?>)</option>
                            <option value="overdue" <?php selected($selected_filter, 'overdue'); ?>>فقط نیازمند استعلام (<?php echo $overdue_count; ?>)</option>
                            <option value="wc_linked" <?php selected($selected_filter, 'wc_linked'); ?>>کالاهای ووکامرس (<?php echo $wc_count; ?>)</option>
                            <optgroup label="بر اساس دسته‌بندی">
                                <?php foreach ($categories as $cat): $count = isset($category_counts[$cat->id]) ? $category_counts[$cat->id] : 0; ?>
                                    <option value="<?php echo esc_attr($cat->id); ?>" <?php selected($selected_filter, $cat->id); ?>><?php echo esc_html($cat->name); ?> (<?php echo $count; ?>)</option>
                                <?php endforeach; ?>
                            </optgroup>
                        </select>
                    </p>
                </form>
            </div>
        </div>
        
        <form method="post">
            <?php wp_nonce_field('pis_bulk_action_nonce', 'pis_bulk_action_nonce'); ?>
            <div class="pis-bulk-actions">
                <select name="bulk_action">
                    <option value="">کارهای دسته‌جمعی</option>
                    <option value="inquiry_done">علامت زدن "استعلام شد"</option>
                    <option value="delete">حذف</option>
                </select>
                <input type="submit" name="bulk_action_apply" class="button" value="اجرا" onclick="return confirm('آیا از اجرای این عملیات روی موارد انتخاب شده مطمئن هستید؟');">
            </div>
            <table class="pis-table">
                <thead>
                    <tr>
                        <th><input type="checkbox" id="select_all_products" class="pis-checkbox"></th>
                        <th>کالا</th>
                        <th>دسته</th>
                        <th>قیمت</th>
                        <th>آخرین استعلام</th>
                        <th>عملیات سریع</th>
                        <th>تنظیمات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($products as $prod): 
                        $today_timestamp = strtotime(current_time('Y-m-d')); 
                        $next_inquiry_timestamp = strtotime($prod->last_inquiry_date . ' + ' . (int)$prod->inquiry_interval_days . ' days'); 
                        $is_overdue = ($today_timestamp > $next_inquiry_timestamp); 
                        $inquiry_done_nonce = wp_create_nonce('pis_inquiry_done_' . $prod->id); 
                        $delete_prod_nonce = wp_create_nonce('pis_delete_prod_' . $prod->id); 
                    ?>
                    <tr id="product-<?php echo $prod->id; ?>" class="<?php if($is_overdue) echo 'pis-overdue'; ?>">
                        <td><input type="checkbox" name="product_ids[]" value="<?php echo $prod->id; ?>" class="pis-checkbox product-checkbox"></td>
                        <td>
                            <?php echo esc_html($prod->name); ?>
                            <?php if ($prod->wc_product_id > 0 && function_exists('get_edit_post_link')): ?>
                            <a href="<?php echo get_edit_post_link($prod->wc_product_id); ?>" target="_blank" title="ویرایش در ووکامرس">🔗</a>
                            <?php endif; ?>
                            <br>
                            <small>برند: <?php echo esc_html($prod->brand); ?></small>
                        </td>
                        <td><?php echo esc_html($prod->category_name ?? 'بدون دسته'); ?></td>
                        <td><?php echo number_format($prod->price); ?> <?php echo $prod->is_dollar ? '$' : 'تومان'; ?></td>
                        <td>
                            <?php echo esc_html(pis_format_date_to_jalali($prod->last_inquiry_date)); ?><br>
                            <small>(نوبت بعدی: <?php echo esc_html(pis_format_date_to_jalali(date('Y-m-d', $next_inquiry_timestamp))); ?>)</small>
                        </td>
                        <td>
                            <a href="<?php echo esc_url(add_query_arg(['section' => 'product_list', 'inquiry_done' => $prod->id, '_wpnonce' => $inquiry_done_nonce])); ?>" class="pis-btn pis-btn-success pis-btn-sm">استعلام شد</a>
                            <form method="post" class="pis-form-inline">
                                <?php wp_nonce_field('pis_update_price_nonce_' . $prod->id, 'pis_update_price_nonce_' . $prod->id); ?>
                                <input type="hidden" name="product_id" value="<?php echo $prod->id; ?>">
                                <input type="number" name="new_price" placeholder="قیمت جدید" required step="any">
                                <button type="submit" name="update_price" class="pis-btn pis-btn-primary pis-btn-sm">بروزرسانی</button>
                            </form>
                        </td>
                        <td class="pis-actions-col">
                            <form method="post" class="pis-inline-edit-form">
                                <?php wp_nonce_field('pis_inline_interval_nonce_' . $prod->id, 'pis_inline_interval_nonce_' . $prod->id); ?>
                                <input type="hidden" name="product_id" value="<?php echo $prod->id; ?>">
                                <input type="number" name="interval_days" value="<?php echo esc_attr($prod->inquiry_interval_days); ?>" min="1" required>
                                <button type="submit" name="update_interval" class="pis-btn pis-btn-primary pis-btn-sm">ذخیره</button>
                            </form>
                            <a href="<?php echo esc_url(add_query_arg(['section' => 'edit_product', 'prod_id' => $prod->id])); ?>" class="pis-btn pis-btn-primary pis-btn-sm">ویرایش کامل</a>
                            <a href="<?php echo esc_url(add_query_arg(['section' => 'product_list', 'delete_prod' => $prod->id, '_wpnonce' => $delete_prod_nonce])); ?>" class="pis-btn pis-btn-danger pis-btn-sm" onclick="return confirm('آیا مطمئن هستید؟')">حذف</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </form>
        <script>
            document.getElementById('select_all_products').addEventListener('click', function(event) { 
                var checkboxes = document.querySelectorAll('.product-checkbox'); 
                for (var checkbox of checkboxes) { 
                    checkbox.checked = event.target.checked; 
                } 
            });
        </script>
    </div> 
    <?php 
    return ob_get_clean(); 
}

// ===================================================================================
// SECTION 5: PUBLIC PRICE LIST VIEWER
// ===================================================================================
add_shortcode('price_list_viewer', 'pis_price_list_viewer_shortcode');
function pis_price_list_viewer_shortcode() { 
    if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); } 
    nocache_headers(); 
    global $wpdb; 
    $table_cats = $wpdb->prefix . 'pis_inquiry_categories'; 
    $table_prods = $wpdb->prefix . 'pis_inquiry_products'; 
    $categories = $wpdb->get_results("SELECT * FROM $table_cats ORDER BY name ASC"); 
    $selected_category_id = isset($_GET['category_id']) ? intval($_GET['category_id']) : 0; 
    $products = []; 
    if ($selected_category_id > 0) { 
        $products = $wpdb->get_results($wpdb->prepare(
            "SELECT name, brand, car_models, price, description, last_inquiry_date, inquiry_interval_days FROM $table_prods WHERE category_id = %d ORDER BY name ASC", 
            $selected_category_id 
        )); 
    } 
    ob_start(); 
    ?> 
    <div class="pis-viewer-container">
        <div class="pis-viewer-card">
            <div class="pis-viewer-header">
                <h2>لیست قیمت محصولات</h2>
            </div>
            <form method="get">
                <div class="pis-form-group">
                    <label for="category_id">یک دسته‌بندی را انتخاب کنید:</label>
                    <select name="category_id" id="category_id">
                        <option value="">-- انتخاب کنید --</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo esc_attr($cat->id); ?>" <?php selected($selected_category_id, $cat->id); ?>><?php echo esc_html($cat->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="pis-btn pis-btn-primary">نمایش</button>
            </form>
            <?php if (!empty($products)): ?>
            <table class="pis-table">
                <thead>
                    <tr>
                        <th>نام کالا</th>
                        <th>برند</th>
                        <th>مناسب برای خودرو</th>
                        <th>توضیحات</th>
                        <th>قیمت (تومان)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($products as $prod): 
                        $today_timestamp = strtotime(current_time('Y-m-d')); 
                        $next_inquiry_timestamp = strtotime($prod->last_inquiry_date . ' + ' . (int)$prod->inquiry_interval_days . ' days'); 
                        $is_overdue = ($today_timestamp > $next_inquiry_timestamp); 
                    ?>
                    <tr class="<?php if ($is_overdue) echo 'pis-overdue'; ?>">
                        <td><?php echo esc_html($prod->name); ?></td>
                        <td><?php echo esc_html($prod->brand); ?></td>
                        <td><?php echo esc_html($prod->car_models); ?></td>
                        <td><?php echo esc_html($prod->description); ?></td>
                        <td><strong><?php echo number_format($prod->price); ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php elseif ($selected_category_id > 0): ?>
            <div class="pis-error-message">
                <p>هیچ کالایی در این دسته‌بندی یافت نشد.</p>
            </div>
            <?php endif; ?>
        </div>
    </div> 
    <?php 
    return ob_get_clean(); 
}
