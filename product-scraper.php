<?php
/**
 * Plugin Name: اسکرپر محصولات پرو
 * Plugin URI: https://arvix.ir
 * Description: افزونه اسکرپ محصولات از هر سایت فروشگاهی (دیجی‌کالا، وردپرس/ووکامرس، شاپیفای و...) - چندلایه ضد بلاک - توسعه توسط تیم آرویکس | توجه: برای دیجی‌کالا شناسه یا لینک دسته‌بندی کافی است، اما برای سایر سایت‌ها باید لینک مستقیم هر محصول دانه‌به‌دانه وارد شود.
 * Version: 4.3.0
 * Author: تیم آرویکس
 * Author URI: https://arvix.ir
 * License: GPL v2 or later
 * Text Domain: product-scraper
 */

if (!defined('ABSPATH')) exit;

define('PS_VERSION', '4.3.0');
define('PS_PATH', plugin_dir_path(__FILE__));
define('PS_URL', plugin_dir_url(__FILE__));
define('PS_DEBUG', true); // برای لاگ‌گیری - false کن بعد از تست

// ============================================
// منوها
// ============================================
add_action('admin_menu', function() {
    add_menu_page('اسکرپر پرو', 'اسکرپر پرو', 'manage_options', 'ps-dashboard', 'ps_dashboard', 'dashicons-download', 56);
    add_submenu_page('ps-dashboard', 'داشبورد', 'داشبورد', 'manage_options', 'ps-dashboard', 'ps_dashboard');
    add_submenu_page('ps-dashboard', 'اسکرپ محصول', 'اسکرپ محصول', 'manage_options', 'ps-product', 'ps_product');
    add_submenu_page('ps-dashboard', 'اسکرپ دسته‌بندی', 'اسکرپ دسته‌بندی', 'manage_options', 'ps-category', 'ps_category');
    add_submenu_page('ps-dashboard', 'تاریخچه', 'تاریخچه', 'manage_options', 'ps-history', 'ps_history');
    add_submenu_page('ps-dashboard', 'تنظیمات', 'تنظیمات', 'manage_options', 'ps-settings', 'ps_settings');
});

// ============================================
// CSS و JS
// ============================================
add_action('admin_enqueue_scripts', function($hook) {
    if (strpos($hook, 'ps-') === false) return;
    wp_enqueue_style('ps-css', PS_URL . 'assets/admin.css', [], PS_VERSION);
    wp_enqueue_script('ps-js', PS_URL . 'assets/admin.js', ['jquery'], PS_VERSION, true);
    wp_localize_script('ps-js', 'PS', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('ps_nonce'),
        'wc' => class_exists('WooCommerce') ? '1' : '0',
    ]);
});

// ============================================
// سیستم درخواست چندلایه ضد بلاک
// ============================================
function ps_log($msg) {
    if (defined('PS_DEBUG') && PS_DEBUG) {
        error_log("[PS] {$msg}");
    }
}

/**
 * دریافت اطلاعات محصول از دیجی‌کالا - چند روش مختلف
 * روش ۱: API v1
 * روش ۲: Page HTML scraping  
 * روش ۳: Next.js data از __NEXT_DATA__
 */
function ps_fetch_product($dkp_id) {
    ps_log("Fetching product: dkp-{$dkp_id}");
    
    // تمیز کردن ID
    $dkp_id = preg_replace('/[^0-9]/', '', $dkp_id);
    
    // ====== روش ۱: API v1 ======
    $data = ps_try_api_v1($dkp_id);
    if ($data) { ps_log("Method 1 (API v1) - SUCCESS"); return $data; }
    ps_log("Method 1 (API v1) - FAILED");
    
    // ====== روش ۲: صفحه محصول مستقیم (HTML+JSON) ======
    $data = ps_try_page_scrape($dkp_id);
    if ($data) { ps_log("Method 2 (Page Scrape) - SUCCESS"); return $data; }
    ps_log("Method 2 (Page Scrape) - FAILED");
    
    // ====== روش ۳: Next.js + mobile API ======
    $data = ps_try_mobile_api($dkp_id);
    if ($data) { ps_log("Method 3 (Mobile API) - SUCCESS"); return $data; }
    ps_log("Method 3 (Mobile API) - FAILED");
    
    // ====== روش ۴: API v2 (با category) ======
    $data = ps_try_api_v2($dkp_id);
    if ($data) { ps_log("Method 4 (API v2) - SUCCESS"); return $data; }
    ps_log("Method 4 (API v2) - FAILED");
    
    ps_log("ALL METHODS FAILED for dkp-{$dkp_id}");
    return false;
}

// ============================================
// روش ۱: API v1 مستقیم
// ============================================
function ps_try_api_v1($id) {
    $urls = [
        "https://api.digikala.com/v1/product/{$id}/",
        "https://api.digikala.com/v1/product/{$id}/?include=price,images,breadcrumb,review",
    ];
    
    foreach ($urls as $url) {
        $body = ps_http_get($url);
        if (!$body) continue;
        
        $json = json_decode($body, true);
        $p = $json['data']['product'] ?? null;
        
        if ($p && !empty($p['title_fa'])) {
            return ps_parse_product_data($id, $p);
        }
    }
    
    return false;
}

// ============================================
// روش ۲: اسکرپ صفحه اصلی محصول (Next.js)
// ============================================
function ps_try_page_scrape($id) {
    $url = "https://www.digikala.com/product/dkp-{$id}/";
    $body = ps_http_get($url);
    if (!$body) return false;
    
    // Digikala از Next.js استفاده می‌کنه
    // __NEXT_DATA__ یا __NEXT_DATA__ داخل script
    if (preg_match('/<script id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $body, $m)) {
        $json = json_decode($m[1], true);
        $props = $json['props']['pageProps']['serverProps']['data']['product'] ?? null;
        
        if ($props && !empty($props['title_fa'])) {
            return ps_parse_product_data($id, $props);
        }
    }
    
    // سعی کن JSON پیدا کنی داخل صفحه
    if (preg_match('/"title_fa":"([^"]+)"/', $body, $title_m)) {
        $product = [
            'dk_id' => $id,
            'title' => json_decode('"'.$title_m[1].'"'),
            'price' => 0,
            'sale_price' => 0,
            'description' => '',
            'images' => [],
            'categories' => [],
        ];
        
        // قیمت
        if (preg_match('/"selling_price":(\d+)/', $body, $pm)) {
            $product['sale_price'] = intval($pm[1]) / 10;
        }
        if (preg_match('/"rrp_price":(\d+)/', $body, $rm)) {
            $product['price'] = intval($rm[1]) / 10;
        }
        
        // تصاویر
        if (preg_match_all('/"url":\["([^"]+\.(jpg|png|webp))(?:_[0-9]+x[0-9]+)?"/i', $body, $im)) {
            foreach ($im[1] as $img) {
                $product['images'][] = $img;
            }
        }
        
        return $product;
    }
    
    return false;
}

// ============================================
// روش ۳: API با user-agent موبایل
// ============================================
function ps_try_mobile_api($id) {
    $args = [
        'timeout' => 30,
        'sslverify' => false,
        'headers' => [
            'Accept' => 'application/json',
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 13; SM-S908B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36',
            'X-Forwarded-For' => '5.160.' . rand(1,255) . '.' . rand(1,255),
            'Referer' => 'https://www.digikala.com/',
        ],
    ];
    
    $response = wp_remote_get("https://api.digikala.com/v1/product/{$id}/", $args);
    
    if (is_wp_error($response)) return false;
    if (wp_remote_retrieve_response_code($response) !== 200) return false;
    
    $body = wp_remote_retrieve_body($response);
    $json = json_decode($body, true);
    $p = $json['data']['product'] ?? null;
    
    if ($p && !empty($p['title_fa'])) {
        return ps_parse_product_data($id, $p);
    }
    
    return false;
}

// ============================================
// روش ۴: API v2
// ============================================
function ps_try_api_v2($id) {
    $args = [
        'timeout' => 30,
        'sslverify' => false,
        'headers' => [
            'Accept' => 'application/json, text/plain, */*',
            'Accept-Language' => 'fa',
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Referer' => 'https://www.digikala.com/',
            'Origin' => 'https://www.digikala.com',
        ],
    ];
    
    $response = wp_remote_get("https://api.digikala.com/v2/product/{$id}/", $args);
    
    if (is_wp_error($response)) return false;
    if (wp_remote_retrieve_response_code($response) !== 200) return false;
    
    $body = wp_remote_retrieve_body($response);
    $json = json_decode($body, true);
    $p = $json['data']['product'] ?? null;
    
    if ($p && !empty($p['title_fa'])) {
        return ps_parse_product_data($id, $p);
    }
    
    return false;
}

// ============================================
// تابع کمکی: تبدیل خروجی API به فرمت یکسان
// ============================================
function ps_parse_product_data($id, $p) {
    $price = 0;
    $sale = 0;
    
    if (isset($p['default_variant']['price'])) {
        $price = intval($p['default_variant']['price']['rrp_price'] ?? 0) / 10;
        $sale = intval($p['default_variant']['price']['selling_price'] ?? 0) / 10;
    }
    
    $images = [];
    if (!empty($p['images']['list'])) {
        foreach ($p['images']['list'] as $img) {
            if (!empty($img['url'][0])) $images[] = $img['url'][0];
        }
    }
    if (empty($images) && !empty($p['images']['main']['url'][0])) {
        $images[] = $p['images']['main']['url'][0];
    }
    
    $cats = [];
    if (!empty($p['breadcrumb'])) {
        foreach ($p['breadcrumb'] as $b) {
            if (!empty($b['title_fa'])) $cats[] = $b['title_fa'];
        }
    }
    
    return [
        'dk_id' => $id,
        'title' => $p['title_fa'] ?? $p['title'] ?? '',
        'price' => $price,
        'sale_price' => $sale,
        'description' => $p['review']['description'] ?? $p['description'] ?? '',
        'images' => $images,
        'categories' => $cats,
    ];
}

// ============================================
// دریافت لیست دسته‌بندی
// ============================================
function ps_fetch_category($cat_slug, $limit = 20) {
    $products = [];
    
    // روش‌های مختلف
    $urls = [
        "https://api.digikala.com/v1/categories/{$cat_slug}/search/?page=1&limit={$limit}",
        "https://api.digikala.com/v1/search/?category_slug={$cat_slug}&page=1&limit={$limit}",
        "https://www.digikala.com/search/category-{$cat_slug}/?page=1",
    ];
    
    foreach ($urls as $url) {
        $body = ps_http_get($url);
        if (!$body) continue;
        
        // API
        $json = json_decode($body, true);
        if (isset($json['data']['products'])) {
            foreach ($json['data']['products'] as $item) {
                $price = 0;
                if (isset($item['default_variant']['price']['selling_price'])) {
                    $price = intval($item['default_variant']['price']['selling_price']) / 10;
                }
                $img = $item['images']['main']['url'][0] ?? '';
                
                $products[] = [
                    'id' => $item['id'] ?? 0,
                    'title' => $item['title_fa'] ?? '',
                    'price' => $price,
                    'image' => $img,
                ];
            }
            break;
        }
        
        // HTML Page
        if (preg_match_all('/dkp-(\d+)/', $body, $ids) && preg_match_all('/"title_fa":"([^"]+)"/', $body, $titles)) {
            foreach ($ids[1] as $i => $pid) {
                $products[] = [
                    'id' => intval($pid),
                    'title' => $titles[1][$i] ?? '',
                    'price' => 0,
                    'image' => '',
                ];
            }
        }
    }
    
    return $products;
}

// ============================================
// اسکرپر عمومی - برای هر سایت فروشگاهی (هر زبانی)
// روش‌ها: 1) JSON-LD (Schema.org) 2) Open Graph 3) Microdata 4) WooCommerce 5) Generic
// ============================================

/**
 * اسکرپ محصول از هر سایت فروشگاهی
 * ترکیب هوشمند داده‌ها از همه روش‌ها برای کامل‌ترین نتیجه
 * @param string $url لینک کامل محصول
 * @return array|false اطلاعات محصول یا false
 */
function ps_fetch_product_generic($url) {
    ps_log("Generic scraper: {$url}");
    
    // اعتبارسنجی URL
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        ps_log("Invalid URL");
        return false;
    }
    
    // فقط http/https
    if (!preg_match('#^https?://#i', $url)) {
        return false;
    }
    
    $html = ps_http_get($url);
    if (!$html || strlen($html) < 500) {
        ps_log("Generic: HTML too short or empty");
        return false;
    }
    
    // تبدیل encoding اگر غیر UTF-8 بود
    $charset = '';
    if (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $cm)) {
        $charset = strtoupper($cm[1]);
    }
    if ($charset && $charset !== 'UTF-8' && function_exists('mb_convert_encoding')) {
        $html = mb_convert_encoding($html, 'UTF-8', $charset);
    }
    
    // ====== اجرای همه روش‌ها و جمع‌آوری داده‌ها ======
    $results = [];
    $methods_tried = [];
    
    $r = ps_extract_jsonld($html, $url);
    if ($r) { $results[] = $r; $methods_tried[] = 'JSON-LD'; ps_log("Method JSON-LD: SUCCESS"); }
    else ps_log("Method JSON-LD: failed");
    
    $r = ps_extract_woocommerce($html, $url);
    if ($r) { $results[] = $r; $methods_tried[] = 'WooCommerce'; ps_log("Method WooCommerce: SUCCESS"); }
    else ps_log("Method WooCommerce: failed");
    
    $r = ps_extract_opengraph($html, $url);
    if ($r) { $results[] = $r; $methods_tried[] = 'OpenGraph'; ps_log("Method OpenGraph: SUCCESS"); }
    else ps_log("Method OpenGraph: failed");
    
    $r = ps_extract_microdata($html, $url);
    if ($r) { $results[] = $r; $methods_tried[] = 'Microdata'; ps_log("Method Microdata: SUCCESS"); }
    else ps_log("Method Microdata: failed");
    
    $r = ps_extract_generic($html, $url);
    if ($r) { $results[] = $r; $methods_tried[] = 'Generic'; ps_log("Method Generic: SUCCESS"); }
    else ps_log("Method Generic: failed");
    
    if (empty($results)) {
        ps_log("ALL methods failed");
        return false;
    }
    
    // ترکیب داده‌ها از همه منابع — اولویت با روش‌های دقیق‌تر
    $merged = ps_combine_product_data($results, $methods_tried);
    
    return $merged;
}

/**
 * ترکیب داده‌های چند منبع برای ساخت کامل‌ترین محصول
 * اولویت: JSON-LD > WooCommerce > OpenGraph > Microdata > Generic
 */
function ps_combine_product_data($results, $methods) {
    if (count($results) === 1) {
        $results[0]['methods_used'] = $methods;
        return $results[0];
    }
    
    // اولویت منابع برای هر فیلد
    $priority = ['JSON-LD' => 1, 'WooCommerce' => 2, 'OpenGraph' => 3, 'Microdata' => 4, 'Generic' => 5];
    
    // مرتب بر اساس اولویت
    usort($results, function($a, $b) use ($priority) {
        $pa = $priority[$a['source_type']] ?? 99;
        $pb = $priority[$b['source_type']] ?? 99;
        return $pa - $pb;
    });
    
    $merged = $results[0]; // پایه: اولین منبع با بالاترین اولویت
    
    // تکمیل فیلدهای خالی از منابع دیگر
    foreach ($results as $r) {
        if (empty($merged['title']) && !empty($r['title'])) $merged['title'] = $r['title'];
        if (empty($merged['description']) && !empty($r['description'])) $merged['description'] = $r['description'];
        if (empty($merged['sale_price']) && !empty($r['sale_price'])) $merged['sale_price'] = $r['sale_price'];
        if (empty($merged['price']) && !empty($r['price'])) $merged['price'] = $r['price'];
        if (empty($merged['images']) && !empty($r['images'])) $merged['images'] = $r['images'];
        // برای دسته‌بندی‌ها: ترکیب و یکتاسازی
        if (!empty($r['categories'])) {
            $merged_cats = array_merge($merged['categories'] ?? [], $r['categories']);
            $merged['categories'] = array_values(array_unique($merged_cats));
        }
    }
    
    // اولویت قیمت: اگر WooCommerce قیمت دارد اما JSON-LD ندارد، از WooCommerce استفاده کن
    foreach ($results as $r) {
        if ($r['source_type'] === 'WooCommerce' && !empty($r['sale_price'])) {
            $merged['sale_price'] = $r['sale_price'];
            if (!empty($r['price'])) $merged['price'] = $r['price'];
            break;
        }
    }
    
    // اگر همه قیمت‌ها صفر بودند، از itemprop استفاده کن (ممکن است دقیق‌تر باشد)
    if (empty($merged['sale_price'])) {
        foreach ($results as $r) {
            if (!empty($r['sale_price'])) {
                $merged['sale_price'] = $r['sale_price'];
                break;
            }
        }
    }
    
    $merged['methods_used'] = $methods;
    return $merged;
}

/**
 * روش ۱: استخراج از JSON-LD (Schema.org Product)
 */
function ps_extract_jsonld($html, $url) {
    // پیدا کردن همه بلاک‌های application/ld+json
    if (!preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
        return false;
    }
    
    foreach ($matches[1] as $json_str) {
        $json_str = trim($json_str);
        if (empty($json_str)) continue;
        
        $data = json_decode($json_str, true);
        if (json_last_error() !== JSON_ERROR_NONE) continue;
        
        // ممکن است آرایه یا تک آبجکت باشد
        $candidates = [];
        if (isset($data['@type'])) {
            $candidates[] = $data;
        }
        if (isset($data[0])) {
            foreach ($data as $d) {
                if (is_array($d) && isset($d['@type'])) $candidates[] = $d;
            }
        }
        // @graph (Yoast SEO)
        if (isset($data['@graph']) && is_array($data['@graph'])) {
            foreach ($data['@graph'] as $d) {
                if (is_array($d) && isset($d['@type'])) $candidates[] = $d;
            }
        }
        
        foreach ($candidates as $c) {
            $type = $c['@type'] ?? '';
            if (is_array($type)) $type = implode('|', $type);
            if (stripos($type, 'Product') === false) continue;
            
            $title = $c['name'] ?? '';
            if (!$title) continue;
            
            // قیمت — پشتیبانی از Offer، AggregateOffer، lowPrice/highPrice
            $price = 0;
            $sale = 0;
            if (isset($c['offers'])) {
                $offers = $c['offers'];
                
                // اگر offers یک آبجکت تکی است
                if (isset($offers['@type']) || isset($offers['price']) || isset($offers['lowPrice'])) {
                    // تشخیص نوع Offer
                    $offer_type = $offers['@type'] ?? '';
                    
                    if (stripos($offer_type, 'AggregateOffer') !== false) {
                        // AggregateOffer: lowPrice = قیمت فروش، highPrice = قیمت اصلی
                        $low = floatval($offers['lowPrice'] ?? 0);
                        $high = floatval($offers['highPrice'] ?? 0);
                        if ($low > 0) {
                            $sale = $low;
                            if ($high > $low) $price = $high;
                        }
                        // اگر offers تودرتو دارد، از اولین استفاده کن
                        if (isset($offers['offers']) && is_array($offers['offers'])) {
                            foreach ($offers['offers'] as $inner_off) {
                                if (!is_array($inner_off)) continue;
                                $p = ps_parse_price($inner_off['price'] ?? '');
                                if ($p > 0 && $sale == 0) {
                                    $sale = $p;
                                    break;
                                }
                            }
                        }
                    } else {
                        // Offer ساده
                        $p = ps_parse_price($offers['price'] ?? '');
                        if ($p > 0) {
                            $sale = $p;
                            if (isset($offers['priceSpecification']['price'])) {
                                $spec_price = ps_parse_price($offers['priceSpecification']['price']);
                                if ($spec_price > 0) $sale = $spec_price;
                            }
                            if (isset($offers['priceValidUntil'])) $price = $p;
                        }
                    }
                } else {
                    // offers یک آرایه از Offer هاست
                    foreach ($offers as $off) {
                        if (!is_array($off)) continue;
                        $p = ps_parse_price($off['price'] ?? '');
                        if ($p > 0 && $sale == 0) {
                            $sale = $p;
                            if (isset($off['priceValidUntil'])) $price = $p;
                        }
                    }
                }
            }
            
            // تصویر
            $images = [];
            if (isset($c['image'])) {
                $imgs = $c['image'];
                if (is_string($imgs)) $images[] = $imgs;
                elseif (is_array($imgs)) {
                    foreach ($imgs as $im) {
                        if (is_string($im)) $images[] = $im;
                        elseif (is_array($im) && isset($im['url'])) $images[] = $im['url'];
                    }
                }
            }
            $images = array_map(function($img) use ($url) {
                return ps_resolve_url($img, $url);
            }, array_filter($images));
            $images = array_unique(array_slice($images, 0, 10));
            
            // توضیحات
            $desc = $c['description'] ?? '';
            
            // دسته‌بندی
            $cats = [];
            if (isset($c['category'])) {
                if (is_string($c['category'])) {
                    // پشتیبانی از جداکننده‌های / و | و >
                    $cats = array_map('trim', preg_split('#[/|>]#', $c['category']));
                } elseif (is_array($c['category'])) {
                    foreach ($c['category'] as $cat) {
                        if (is_string($cat)) $cats[] = $cat;
                        elseif (is_array($cat) && isset($cat['name'])) $cats[] = $cat['name'];
                    }
                }
            }
            
            // برند — اگر | دارد، فقط بخش فارسی را بگیر
            if (isset($c['brand']['name'])) {
                $brand = $c['brand']['name'];
                // اگر "X|Y" است، هر دو را اضافه کن
                $brand_parts = array_map('trim', preg_split('#\|#', $brand));
                foreach ($brand_parts as $bp) {
                    if ($bp && !in_array($bp, $cats)) $cats[] = $bp;
                }
            }
            
            return [
                'dk_id' => 'web-' . md5($url),
                'title' => ps_clean_text($title),
                'price' => $price,
                'sale_price' => $sale,
                'description' => ps_clean_text($desc),
                'images' => $images,
                'categories' => array_filter($cats),
                'source_url' => $url,
                'source_type' => 'json-ld',
            ];
        }
    }
    
    return false;
}

/**
 * روش ۲: Open Graph + Meta tags
 */
function ps_extract_opengraph($html, $url) {
    $title = '';
    $desc = '';
    $images = [];
    $price = 0;
    
    // og:title
    if (preg_match('#<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $title = $m[1];
    } elseif (preg_match('#<meta[^>]+name=["\']title["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $title = $m[1];
    }
    
    // og:description
    if (preg_match('#<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $desc = $m[1];
    } elseif (preg_match('#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $desc = $m[1];
    }
    
    // og:image
    if (preg_match_all('#<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $images = $m[1];
    }
    
    // product:price:amount (Facebook Product)
    if (preg_match('#<meta[^>]+property=["\']product:price:amount["\'][^>]+content=["\']([\d.]+)["\']#i', $html, $m)) {
        $price = floatval($m[1]);
    }
    
    // twitter:title fallback
    if (!$title && preg_match('#<meta[^>]+name=["\']twitter:title["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $title = $m[1];
    }
    if (!$images && preg_match('#<meta[^>]+name=["\']twitter:image["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $images[] = $m[1];
    }
    
    if (!$title) return false;
    
    $images = array_map(function($img) use ($url) {
        return ps_resolve_url($img, $url);
    }, $images);
    $images = array_unique(array_slice($images, 0, 10));
    
    return [
        'dk_id' => 'web-' . md5($url),
        'title' => ps_clean_text($title),
        'price' => 0,
        'sale_price' => $price,
        'description' => ps_clean_text($desc),
        'images' => $images,
        'categories' => [],
        'source_url' => $url,
        'source_type' => 'opengraph',
    ];
}

/**
 * روش ۳: Microdata (itemprop)
 */
function ps_extract_microdata($html, $url) {
    // باید itemprop="name" در scope یک Product باشد
    $title = '';
    $desc = '';
    $images = [];
    $price = 0;
    
    if (preg_match('#<[^>]+itemtype=["\']https?://schema\.org/Product["\'][^>]*>(.*?)(?:</div>\s*){0,3}#is', $html, $pm)) {
        $block = $pm[1];
        
        if (preg_match('#<[^>]+itemprop=["\']name["\'][^>]*>([^<]+)<#i', $block, $m)) {
            $title = trim($m[1]);
        }
        if (preg_match('#<[^>]+itemprop=["\']description["\'][^>]*>([^<]+)<#i', $block, $m)) {
            $desc = trim($m[1]);
        }
        if (preg_match_all('#<[^>]+itemprop=["\']image["\'][^>]+(?:src|content)=["\']([^"\']+)["\']#i', $block, $m)) {
            $images = $m[1];
        }
        if (preg_match('#<[^>]+itemprop=["\']price["\'][^>]+content=["\']([\d.]+)["\']#i', $block, $m)) {
            $price = ps_parse_price($m[1]);
        }
    }
    
    if (!$title) return false;
    
    $images = array_map(function($img) use ($url) {
        return ps_resolve_url($img, $url);
    }, $images);
    
    return [
        'dk_id' => 'web-' . md5($url),
        'title' => ps_clean_text($title),
        'price' => 0,
        'sale_price' => $price,
        'description' => ps_clean_text($desc),
        'images' => array_unique(array_slice($images, 0, 10)),
        'categories' => [],
        'source_url' => $url,
        'source_type' => 'microdata',
    ];
}

/**
 * روش ۴: WordPress / WooCommerce selectors — پشتیبانی از قالب‌های مختلف
 * شامل: ووکامرس استاندارد، المنتور، Divi، Flatsome، Storefront، قالب‌های فارسی
 */
function ps_extract_woocommerce($html, $url) {
    $title = '';
    $desc = '';
    $images = [];
    $price = 0;
    $regular = 0;
    $cats = [];
    
    // ========== عنوان محصول ==========
    // روش‌های مختلف بر اساس قالب
    $title_patterns = [
        '#<h1[^>]*class=["\'][^"\']*product_title[^"\']*["\'][^>]*>(.*?)</h1>#is',     // ووکامرس استاندارد
        '#<h1[^>]*class=["\'][^"\']*product-single-title[^"\']*["\'][^>]*>(.*?)</h1>#is', // قالب‌های تجاری
        '#<h1[^>]*class=["\'][^"\']*entry-title[^"\']*["\'][^>]*>(.*?)</h1>#is',         // استاندارد WP
        '#<h1[^>]*class=["\'][^"\']*fl-post-title[^"\']*["\'][^>]*>(.*?)</h1>#is',       // Flatsome-like
        '#<h2[^>]*class=["\'][^"\']*product_title[^"\']*["\'][^>]*>(.*?)</h2>#is',       // برخی قالب‌ها از h2 استفاده می‌کنند
        '#<h1[^>]*itemprop=["\']name["\'][^>]*>(.*?)</h1>#is',                            // itemprop
        '#<h1[^>]*id=["\']product-title[^"\']*["\'][^>]*>(.*?)</h1>#is',                  // قالب‌های فارسی
        '#<h1[^>]*data-product-title[^>]*>(.*?)</h1>#is',
        // المنتور: h1 با classی شامل product
        '#<h1[^>]*class=["\'][^"\']*\bproduct\b[^"\']*["\'][^>]*>(.*?)</h1>#is',
        // عمومی: اولین h1 در صفحه
        '#<h1[^>]*>(.*?)</h1>#is',
    ];
    foreach ($title_patterns as $pat) {
        if (preg_match($pat, $html, $m)) {
            $t = trim(strip_tags($m[1]));
            if (mb_strlen($t) >= 3 && mb_strlen($t) <= 500) {
                $title = $t;
                break;
            }
        }
    }
    
    if (!$title) return false;
    
    // ========== قیمت محصول ==========
    // روش‌های مختلف برای قیمت
    // 1. woocommerce-Price-amount
    // 2. .price
    // 3. .product-price
    // 4. data-price attribute
    // 5. المنتور: .elementor-price
    // 6. JSON داخل صفحه با price
    
    // قیمت فروش (ins یا اولین price)
    $sale_patterns = [
        '#<ins[^>]*>.*?<[^>]*class=["\'][^"\']*woocommerce-Price-amount[^"\']*["\'][^>]*>(.*?)<#is',
        '#<span[^>]*class=["\'][^"\']*woocommerce-Price-amount[^"\']*["\'][^>]*>(.*?)</span>#is',
        '#<span[^>]*class=["\'][^"\']*price[^"\']*["\'][^>]*>(.*?)</span>#is',
        '#<div[^>]*class=["\'][^"\']*price[^"\']*["\'][^>]*>(.*?)</div>#is',
        '#<span[^>]*class=["\'][^"\']*product-price[^"\']*["\'][^>]*>(.*?)</span>#is',
        '#<[^>]*data-price=["\']([\d.]+)["\'][^>]*>#i',
        '#<[^>]*itemprop=["\']price["\'][^>]+content=["\']([\d.]+)["\']#i',
    ];
    foreach ($sale_patterns as $pat) {
        if (preg_match($pat, $html, $m)) {
            $p = ps_parse_price($m[1]);
            if ($p > 0) {
                $price = $p;
                break;
            }
        }
    }
    
    // قیمت اصلی (del)
    $regular_patterns = [
        '#<del[^>]*>.*?<[^>]*class=["\'][^"\']*woocommerce-Price-amount[^"\']*["\'][^>]*>(.*?)<#is',
        '#<del[^>]*>.*?<span[^>]*>(.*?)</span>#is',
        '#<span[^>]*class=["\'][^"\']*regular-price[^"\']*["\'][^>]*>(.*?)</span>#is',
        '#<span[^>]*class=["\'][^"\']*old-price[^"\']*["\'][^>]*>(.*?)</span>#is',
        '#<del[^>]*>(.*?)</del>#is',
    ];
    foreach ($regular_patterns as $pat) {
        if (preg_match($pat, $html, $m)) {
            $p = ps_parse_price($m[1]);
            if ($p > 0) {
                $regular = $p;
                break;
            }
        }
    }
    
    // ========== توضیحات ==========
    $desc_patterns = [
        '#<div[^>]*class=["\'][^"\']*woocommerce-product-details__short-description[^"\']*["\'][^>]*>(.*?)</div>#is',
        '#<div[^>]*id=["\']tab-description["\'][^>]*>(.*?)</div>#is',
        '#<div[^>]*class=["\'][^"\']*product-short-description[^"\']*["\'][^>]*>(.*?)</div>#is',
        '#<div[^>]*itemprop=["\']description["\'][^>]*>(.*?)</div>#is',
        '#<div[^>]*class=["\'][^"\']*description[^"\']*["\'][^>]*>(.*?)</div>#is',
        '#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']#i',
        '#<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']#i',
    ];
    foreach ($desc_patterns as $pat) {
        if (preg_match($pat, $html, $m)) {
            $d = trim(strip_tags($m[1]));
            if (mb_strlen($d) >= 10) {
                $desc = $d;
                break;
            }
        }
    }
    
    // ========== تصاویر ==========
    // 1. ووکامرس گالری
    if (preg_match_all('#<div[^>]*class=["\'][^"\']*woocommerce-product-gallery__image[^"\']*["\'][^>]*>.*?<img[^>]+(?:data-src|src)=["\']([^"\']+)["\']#is', $html, $m)) {
        $images = $m[1];
    }
    // 2. data-src (lazy load)
    if (!$images && preg_match_all('#<img[^>]+data-src=["\']([^"\']+)["\'][^>]*class=["\'][^"\']*(?:wp-post-image|product|attachment)[^"\']*["\']#i', $html, $m)) {
        $images = $m[1];
    }
    // 3. wp-post-image
    if (!$images && preg_match('#<img[^>]+class=["\'][^"\']*wp-post-image[^"\']*["\'][^>]+src=["\']([^"\']+)["\']#i', $html, $m)) {
        $images[] = $m[1];
    }
    // 4. attachment-shop_single
    if (!$images && preg_match_all('#<img[^>]+class=["\'][^"\']*attachment[^"\']*["\'][^>]+src=["\']([^"\']+)["\']#i', $html, $m)) {
        $images = array_slice($m[1], 0, 5);
    }
    // 5. og:image
    if (!$images && preg_match_all('#<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
        $images = $m[1];
    }
    // 6. همه تصاویر با data-large_image (ووکامرس گالری)
    if (!$images && preg_match_all('#data-large_image=["\']([^"\']+)["\']#i', $html, $m)) {
        $images = $m[1];
    }
    
    // ========== دسته‌بندی ==========
    // 1. posted_in (ووکامرس)
    if (preg_match_all('#posted_in[^<]*<a[^>]*>([^<]+)</a>#i', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    // 2. rel=tag
    if (preg_match_all('#<a[^>]+rel=["\']tag["\'][^>]*>([^<]+)</a>#i', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    // 3. tagged_in
    if (preg_match_all('#tagged_in[^<]*<a[^>]*>([^<]+)</a>#i', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    // 4. .product-cat a
    if (preg_match_all('#<a[^>]+class=["\'][^"\']*product-cat[^"\']*["\'][^>]*>([^<]+)</a>#i', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    // 5. breadcrumb با دسته‌بندی
    if (preg_match_all('#<span[^>]*class=["\'][^"\']*breadcrumb[^"\']*["\'][^>]*>.*?<a[^>]*>([^<]+)</a>#is', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    // 6. schema breadcrumb
    if (preg_match_all('#<[^>]+itemprop=["\']item["\'][^>]*>.*?<span[^>]*itemprop=["\']name["\'][^>]*>([^<]+)</span>#is', $html, $m)) {
        $cats = array_merge($cats, $m[1]);
    }
    
    // تبدیل URL‌های تصاویر
    $images = array_map(function($img) use ($url) {
        return ps_resolve_url($img, $url);
    }, $images);
    // فیلتر کردن تصاویر آیکون/logo
    $images = array_filter($images, function($img) {
        if (preg_match('/(logo|icon|avatar|emoji|sprite)/i', $img)) return false;
        if (strpos($img, 'data:') === 0) return false;
        return true;
    });
    
    return [
        'dk_id' => 'web-' . md5($url),
        'title' => ps_clean_text($title),
        'price' => $regular,
        'sale_price' => $price,
        'description' => ps_clean_text($desc),
        'images' => array_unique(array_slice(array_values($images), 0, 10)),
        'categories' => array_filter(array_map('trim', $cats)),
        'source_url' => $url,
        'source_type' => 'woocommerce',
    ];
}

/**
 * روش ۵: Generic selectors (fallback نهایی)
 */
function ps_extract_generic($html, $url) {
    $title = '';
    $images = [];
    $price = 0;
    
    // title: <title> tag
    if (preg_match('#<title[^>]*>([^<]+)</title>#i', $html, $m)) {
        $title = trim($m[1]);
        // حذف پسوندهای رایج سایت
        $title = preg_replace('/\s*[|\-–—]\s*.*$/', '', $title);
    }
    // h1 fallback
    if (!$title && preg_match('#<h1[^>]*>(.*?)</h1>#is', $html, $m)) {
        $title = trim(strip_tags($m[1]));
    }
    
    // images: اولین تصویر بزرگ
    if (preg_match_all('#<img[^>]+src=["\']([^"\']+)["\'][^>]*>#i', $html, $m)) {
        foreach ($m[1] as $img) {
            // فقط تصاویر با اندازه نامعتبر بزرگ
            if (strpos($img, 'logo') !== false || strpos($img, 'icon') !== false || strpos($img, 'avatar') !== false) continue;
            $images[] = $img;
            if (count($images) >= 5) break;
        }
    }
    
    if (!$title) return false;
    
    $images = array_map(function($img) use ($url) {
        return ps_resolve_url($img, $url);
    }, $images);
    
    return [
        'dk_id' => 'web-' . md5($url),
        'title' => ps_clean_text($title),
        'price' => 0,
        'sale_price' => $price,
        'description' => '',
        'images' => array_unique(array_slice($images, 0, 10)),
        'categories' => [],
        'source_url' => $url,
        'source_type' => 'generic',
    ];
}

// ============================================
// توابع کمکی برای اسکرپر عمومی
// ============================================

/**
 * تبدیل URL نسبی به مطلق
 */
function ps_resolve_url($relative, $base) {
    $relative = trim(html_entity_decode($relative));
    if (empty($relative)) return '';
    
    // اگر مطلق است
    if (preg_match('#^https?://#i', $relative)) return $relative;
    // اگر data URI است
    if (strpos($relative, 'data:') === 0) return '';
    
    $base_parts = parse_url($base);
    $scheme = $base_parts['scheme'] ?? 'https';
    $host = $base_parts['host'] ?? '';
    
    // // → https://
    if (strpos($relative, '//') === 0) {
        return $scheme . ':' . $relative;
    }
    // /path → https://host/path
    if (strpos($relative, '/') === 0) {
        return $scheme . '://' . $host . $relative;
    }
    // relative path
    $base_path = dirname($base_parts['path'] ?? '/');
    return $scheme . '://' . $host . $base_path . '/' . $relative;
}

/**
 * پاکسازی متن (حذف HTML entities و whitespace اضافی)
 */
function ps_clean_text($text) {
    if (empty($text)) return '';
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = strip_tags($text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

/**
 * تبدیل اعداد فارسی/عربی به انگلیسی و استخراج عدد از رشته
 * پشتیبانی از: ۰۱۲۳۴۵۶۷۸۹ (فارسی) و ٠١٢٣٤٥٦٧٨٩ (عربی) و ,
 */
function ps_parse_price($text) {
    if (empty($text)) return 0;
    // تبدیل اعداد فارسی و عربی به انگلیسی
    $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $english = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    $text = str_replace($persian, $english, $text);
    // حذف هر چیزی غیر از عدد و نقطه
    $text = preg_replace('/[^\d.]/', '', $text);
    $val = floatval($text);
    return $val;
}

// ============================================
// درخواست HTTP مشترک
// ============================================
function ps_http_get($url) {
    // تشخیص هاست برای تنظیم referer مناسب
    $host = parse_url($url, PHP_URL_HOST) ?? '';
    $referer = 'https://' . $host . '/';
    
    // headers کامل مرورگر واقعی - شبیه‌سازی Chrome 121
    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
        'Accept-Language: fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
        'Accept-Encoding: gzip, deflate, br',
        'Cache-Control: no-cache',
        'Pragma: no-cache',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36',
        'Referer: ' . $referer,
        'Origin: ' . $referer,
        'Sec-Ch-Ua: "Not A(Brand";v="99", "Google Chrome";v="121", "Chromium";v="121"',
        'Sec-Ch-Ua-Mobile: ?0',
        'Sec-Ch-Ua-Platform: "Windows"',
        'Sec-Fetch-Dest: document',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-Site: same-origin',
        'Sec-Fetch-User: ?1',
        'Upgrade-Insecure-Requests: 1',
        'Connection: keep-alive',
    ];
    
    // روش ۱: cURL (پیشنهادی)
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => '', // خودکار gzip/deflate
            CURLOPT_COOKIEJAR => tempnam(sys_get_temp_dir(), 'ps_cookie'),
            CURLOPT_COOKIEFILE => tempnam(sys_get_temp_dir(), 'ps_cookie'),
        ]);
        
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        
        if ($body && $code === 200) return $body;
        ps_log("cURL: HTTP {$code} | err: {$err} | {$url}");
    }
    
    // روش ۲: wp_remote_get
    $response = wp_remote_get($url, [
        'timeout' => 30,
        'sslverify' => false,
        'redirection' => 5,
        'headers' => [
            'Accept' => 'text/html,application/xhtml+xml,*/*',
            'Accept-Language' => 'fa-IR,fa;q=0.9,en;q=0.7',
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36',
            'Referer' => $referer,
        ],
    ]);
    
    if (is_wp_error($response)) {
        ps_log("wp_remote_get error: " . $response->get_error_message());
        return false;
    }
    if (wp_remote_retrieve_response_code($response) !== 200) {
        ps_log("wp_remote_get: HTTP " . wp_remote_retrieve_response_code($response));
        return false;
    }
    
    return wp_remote_retrieve_body($response);
}

// ============================================
// ذخیره در ووکامرس
// ============================================
function ps_save_to_wc($data, $opts = []) {
    $opts = wp_parse_args($opts, [
        'publish' => true,
        'images' => true,
        'cats' => true,
        'mult' => 1.0,
    ]);
    
    try {
        $product = new WC_Product_Simple();
        $product->set_name($data['title']);
        
        $mult = max(0.1, floatval($opts['mult']));
        $price = intval($data['price'] * $mult);
        $sale = intval($data['sale_price'] * $mult);
        
        if ($sale > 0 && $sale < $price) {
            $product->set_regular_price(strval($price));
            $product->set_sale_price(strval($sale));
        } elseif ($sale > 0) {
            $product->set_regular_price(strval($sale));
        } elseif ($price > 0) {
            $product->set_regular_price(strval($price));
        }
        
        if (!empty($data['description'])) {
            $product->set_description(wp_kses_post($data['description']));
        }
        
        $product->set_status($opts['publish'] ? 'publish' : 'draft');
        $product->set_stock_status('instock');
        $product->set_catalog_visibility('visible');
        
        $pid = $product->save();
        if (!$pid) return false;
        
        // دسته‌بندی خودکار سلسله‌مراتبی (مثل ساختار دیجی‌کالا)
        // مثال: موبایل ← گوشی موبایل ← گوشی سامسونگ
        if ($opts['cats'] && !empty($data['categories'])) {
            $cat_ids = [];
            $parent_id = 0;
            foreach ($data['categories'] as $name) {
                $name = trim($name);
                if (!$name) continue;
                
                // جستجوی دسته با همین نام زیر همین پدر (برای حفظ ساختار تودرتو)
                $existing = get_terms([
                    'taxonomy' => 'product_cat',
                    'name' => $name,
                    'parent' => $parent_id,
                    'hide_empty' => false,
                    'number' => 1,
                ]);
                
                if (!is_wp_error($existing) && !empty($existing)) {
                    $term_id = $existing[0]->term_id;
                } else {
                    // ایجاد دسته جدید به‌عنوان فرزند دسته بالاتر
                    $new = wp_insert_term($name, 'product_cat', ['parent' => $parent_id]);
                    if (is_wp_error($new)) continue;
                    $term_id = $new['term_id'];
                }
                
                $cat_ids[] = $term_id;
                $parent_id = $term_id; // سطح بعدی زیر این دسته
            }
            
            // اختصاص همه سطوح دسته به محصول (مثل دیجی‌کالا)
            if ($cat_ids) {
                wp_set_object_terms($pid, $cat_ids, 'product_cat');
            }
        }
        
        // تصاویر
        if ($opts['images'] && !empty($data['images'])) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            
            $gallery = [];
            $first = true;
            foreach ($data['images'] as $img_url) {
                $tmp = download_url($img_url);
                if (is_wp_error($tmp)) continue;
                $att = media_handle_sideload(['name' => uniqid('p') . '.jpg', 'tmp_name' => $tmp], $pid);
                @unlink($tmp);
                if (is_wp_error($att)) continue;
                if ($first) { set_post_thumbnail($pid, $att); $first = false; } else { $gallery[] = $att; }
            }
            if ($gallery) update_post_meta($pid, '_product_image_gallery', implode(',', $gallery));
        }
        
        update_post_meta($pid, '_ps_digikala_id', $data['dk_id']);
        update_post_meta($pid, '_ps_imported', current_time('mysql'));
        if (!empty($data['source_url'])) update_post_meta($pid, '_ps_source_url', $data['source_url']);
        if (!empty($data['source_type'])) update_post_meta($pid, '_ps_source_type', $data['source_type']);
        
        return $pid;
        
    } catch (Exception $e) {
        ps_log("Save error: " . $e->getMessage());
        return false;
    }
}

// ============================================
// AJAX handlers
// ============================================

// تست
add_action('wp_ajax_ps_test', function() {
    check_ajax_referer('ps_nonce', 'nonce');
    $id = intval($_POST['dkp'] ?? 11635822);
    $data = ps_fetch_product($id);
    if ($data) wp_send_json_success('✅ موفق! محصول: ' . $data['title'] . ' - قیمت: ' . number_format($data['sale_price']) . ' ت');
    else wp_send_json_error('❌ همه روش‌ها ناموفق. شاید API تغییر کرده. لاگ رو چک کنید.');
});

// پیش‌نمایش
add_action('wp_ajax_ps_preview', function() {
    check_ajax_referer('ps_nonce', 'nonce');
    $url = sanitize_text_field($_POST['url'] ?? '');
    
    if (empty($url)) {
        wp_send_json_error('لینک را وارد کنید');
    }
    
    // تشخیص ديجی‌کالا vs سایت‌های دیگر
    $data = null;
    if (preg_match('/dkp-(\d+)/', $url, $m)) {
        // ديجی‌کالا
        $data = ps_fetch_product($m[1]);
        if ($data) $data['source_type'] = 'digikala';
    } elseif (preg_match('#digikala\.com#i', $url)) {
        // لینک ديجی‌کالا بدون dkp - تلاش با URL کامل
        $data = ps_fetch_product(basename(parse_url($url, PHP_URL_PATH)));
    } else {
        // سایت‌های دیگر - اسکرپر عمومی
        $data = ps_fetch_product_generic($url);
    }
    
    if (!$data) {
        // بررسی اینکه آیا HTML اصلا دریافت شده
        $test_html = ps_http_get($url);
        if (!$test_html) {
            wp_send_json_error('❌ سایت قابل دسترس نیست یا ضد بلاک دارد. بررسی کنید:\n• لینک درست است\n• سایت آنلاین است\n• سایت Cloudflare/آنتی‌بات ندارد');
        } elseif (strlen($test_html) < 1000) {
            wp_send_json_error('❌ صفحه دریافت شد اما محتوای کافی ندارد. ممکن است سایت نیاز به JavaScript داشته باشد یا ضد بلاک داشته باشد.');
        } else {
            wp_send_json_error('❌ صفحه دریافت شد اما محصولی شناسایی نشد. بررسی کنید لینک مستقیم محصول باشد. لاگ: wp-content/debug.log');
        }
    } else {
        wp_send_json_success($data);
    }
});

// ذخیره تکی
add_action('wp_ajax_ps_import', function() {
    check_ajax_referer('ps_nonce', 'nonce');
    if (!class_exists('WooCommerce')) wp_send_json_error('ووکامرس نصب نیست!');
    
    $url = sanitize_text_field($_POST['url'] ?? '');
    if (empty($url)) wp_send_json_error('لینک را وارد کنید');
    
    // تشخیص منبع
    $data = null;
    if (preg_match('/dkp-(\d+)/', $url, $m)) {
        $data = ps_fetch_product($m[1]);
        if ($data) $data['source_type'] = 'digikala';
    } elseif (preg_match('#digikala\.com#i', $url)) {
        $data = ps_fetch_product(basename(parse_url($url, PHP_URL_PATH)));
    } else {
        $data = ps_fetch_product_generic($url);
    }
    
    if (!$data) wp_send_json_error('دریافت محصول ناموفق - همه روش‌ها شکست خوردند');
    
    $pid = ps_save_to_wc($data, [
        'publish' => !empty($_POST['publish']),
        'images' => !empty($_POST['images']),
        'cats' => !empty($_POST['cats']),
        'mult' => floatval($_POST['mult'] ?? 1),
    ]);
    
    if (!$pid) wp_send_json_error('خطا در ذخیره محصول');
    else wp_send_json_success(['pid' => $pid, 'title' => $data['title'], 'edit' => admin_url("post.php?post={$pid}&action=edit")]);
});

// اسکن دسته‌بندی
add_action('wp_ajax_ps_scan', function() {
    check_ajax_referer('ps_nonce', 'nonce');
    $url = sanitize_text_field($_POST['url'] ?? '');
    $limit = min(50, max(1, intval($_POST['limit'] ?? 20)));
    
    if (!preg_match('/category-([a-z0-9-]+)/i', $url, $m)) {
        wp_send_json_error('لینک باید category-XXXXX داشته باشد');
    }
    
    $products = ps_fetch_category($m[1], $limit);
    if (empty($products)) wp_send_json_error('محصولی یافت نشد');
    else wp_send_json_success(['count' => count($products), 'products' => $products]);
});

// ذخیره گروهی
add_action('wp_ajax_ps_bulk', function() {
    check_ajax_referer('ps_nonce', 'nonce');
    if (!class_exists('WooCommerce')) wp_send_json_error('ووکامرس نصب نیست!');
    
    $ids = array_map('intval', $_POST['ids'] ?? []);
    if (empty($ids)) wp_send_json_error('محصولی انتخاب نشده');
    
    $opts = ['publish' => !empty($_POST['publish']), 'images' => !empty($_POST['images']), 'cats' => !empty($_POST['cats']), 'mult' => floatval($_POST['mult'] ?? 1)];
    
    $ok = 0; $fail = 0; $results = [];
    foreach ($ids as $dk_id) {
        $data = ps_fetch_product($dk_id);
        if (!$data) { $fail++; $results[] = ['ok' => false, 'id' => $dk_id, 'msg' => 'دریافت نشد']; continue; }
        $pid = ps_save_to_wc($data, $opts);
        if ($pid) { $ok++; $results[] = ['ok' => true, 'title' => $data['title'], 'pid' => $pid]; }
        else { $fail++; $results[] = ['ok' => false, 'id' => $dk_id, 'msg' => 'ذخیره نشد']; }
        usleep(500000);
    }
    
    wp_send_json_success(['ok' => $ok, 'fail' => $fail, 'results' => $results]);
});

// ============================================
// صفحات HTML
// ============================================

/**
 * هدر زیبا با لوگو - جای لوگو در پوشه assets/logo.png قرار می‌گیرد
 * اگر فایل لوگو وجود داشته باشد نمایش داده می‌شود، در غیر این صورت آیکون پیش‌فرض
 */
function ps_header_html($title, $subtitle = '', $icon = '🚀') {
    $logo_path = PS_PATH . 'assets/logo.png';
    $logo_url = PS_URL . 'assets/logo.png';
    $has_logo = file_exists($logo_path);
    ?>
    <div class="ps-header">
        <div class="ps-header-brand">
            <div class="ps-logo<?php echo $has_logo ? ' ps-has-logo' : ''; ?>">
                <?php if ($has_logo): ?>
                    <img src="<?php echo esc_url($logo_url); ?>" alt="لوگو آرویکس">
                <?php else: ?>
                    <?php echo $icon; ?>
                <?php endif; ?>
            </div>
            <div class="ps-header-title">
                <h1><?php echo esc_html($title); ?> <small>v<?php echo PS_VERSION; ?></small></h1>
                <?php if ($subtitle): ?>
                    <div class="ps-header-subtitle"><?php echo esc_html($subtitle); ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if (class_exists('WooCommerce')): ?>
            <div class="ps-header-status">
                <span class="ps-status-dot"></span>
                ووکامرس فعال
            </div>
        <?php else: ?>
            <div class="ps-header-status" style="background:rgba(239,68,68,0.15);border-color:rgba(239,68,68,0.3);color:#fca5a5;">
                <span class="ps-status-dot" style="background:#f87171;box-shadow:0 0 12px #f87171;"></span>
                ووکامرس غیرفعال
            </div>
        <?php endif; ?>
    </div>
    <?php
}

function ps_dashboard() {
    ?>
    <div class="wrap ps-wrap">
        <?php ps_header_html('اسکرپر پرو', 'دریافت محصول از هر سایت فروشگاهی — دیجی‌کالا، وردپرس/ووکامرس، شاپیفای، مجنتو و...', '🚀'); ?>
        <?php echo class_exists('WooCommerce') ? '' : '<div class="notice notice-error"><p>❌ ووکامرس نصب نیست — برای ذخیره محصولات نیاز به ووکامرس دارید.</p></div>'; ?>
        <div class="ps-box ps-welcome"><h2>🌐 پشتیبانی از هر سایت فروشگاهی</h2><p>افزونه به‌طور هوشمند نوع سایت را تشخیص می‌دهد: برای دیجی‌کالا از ۴ روش اختصاصی ضد بلاک استفاده می‌کند، و برای سایر سایت‌ها از ۵ روش استاندارد وب (JSON-LD، Open Graph، Microdata، WooCommerce، Generic) بهره می‌برد. هر زبانی پشتیبانی می‌شود.</p>
            <div class="ps-btns">
                <a href="<?php echo admin_url('admin.php?page=ps-product'); ?>" class="button button-hero">🔗 اسکرپ محصول تکی</a>
                <a href="<?php echo admin_url('admin.php?page=ps-category'); ?>" class="button button-hero">📁 اسکرپ دسته‌بندی</a>
            </div>
        </div>
        
        <div class="ps-box" style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border-color:#fde68a;">
            <h3 style="color:#92400e;">⚠️ تفاوت دیجی‌کالا با سایر سایت‌ها — مهم!</h3>
            <div style="padding:8px 0;">
                <p style="color:#78350f;line-height:1.9;margin-bottom:14px;">
                    <b>۱. دیجی‌کالا:</b> می‌توانید فقط شناسه محصول (مثل <code>dkp-4276351</code>) یا لینک دسته‌بندی را وارد کنید. افزونه خودش لیست محصولات را پیدا می‌کند. همچنین <b>اسکرپ گروهی دسته‌بندی</b> پشتیبانی می‌شود.
                </p>
                <p style="color:#78350f;line-height:1.9;margin-bottom:14px;">
                    <b>۲. سایر سایت‌ها (وردپرس/ووکامرس، شاپیفای، فروشگاه‌های فارسی و...):</b> باید <b>لینک کامل هر محصول را دانه‌به‌دانه</b> وارد کنید. اسکرپر عمومی فقط یک صفحه محصول را پردازش می‌کند، نه صفحه دسته‌بندی.
                </p>
                <div style="background:#fff;border:1px solid #fde68a;border-radius:10px;padding:14px;margin-top:10px;">
                    <p style="margin:0 0 8px;font-weight:600;color:#92400e;">📋 مثال:</p>
                    <p style="margin:0;color:#78350f;font-size:13px;line-height:1.8;">
                        ❌ <span style="text-decoration:line-through;color:#b91c1c;">https://example-shop.com/category/phones/</span> → <span style="color:#b91c1c;">این صفحه دسته‌بندی است و محصول نمی‌دهد</span><br>
                        ✅ https://example-shop.com/product/iphone-15-pro-max/ → <span style="color:#065f46;font-weight:600;">این لینک مستقیم محصول است و کار می‌کند</span>
                    </p>
                </div>
                <p style="color:#78350f;line-height:1.9;margin-top:14px;margin-bottom:0;">
                    💡 <b>راهنما:</b> برای اسکرپ چند محصول از یک سایت، لینک هر محصول را جداگانه در صفحه «اسکرپ محصول» وارد و ذخیره کنید. می‌توانید بعداً از صفحه «تاریخچه» همه محصولات را ببینید.
                </p>
            </div>
        </div>
        
        <div class="ps-box"><h3>📌 نمونه لینک‌های قابل قبول</h3><p style="color:#64748b;margin:8px 0 12px;">برای دیجی‌کالا شناسه یا لینک، برای سایر سایت‌ها فقط لینک مستقیم محصول:</p><code>https://www.digikala.com/product/dkp-4276351/</code><br><code>https://example-shop.com/product/iphone-14/</code><br><code>https://woo-store.ir/shop/t-shirt/</code></div>
        <?php ps_footer_html(); ?>
    </div>
    <?php
}

function ps_product() {
    ?>
    <div class="wrap ps-wrap">
        <?php ps_header_html('اسکرپ محصول', 'لینک محصول را از هر سایت فروشگاهی وارد کنید', '🔗'); ?>
        
        <div class="ps-box" style="background:linear-gradient(135deg,#eff6ff,#dbeafe);border-color:#93c5fd;">
            <h3 style="color:#1e40af;">ℹ️ راهنمای لینک محصول</h3>
            <p style="color:#1e3a8a;line-height:1.8;margin:0;">
                • <b>دیجی‌کالا:</b> می‌توانید شناسه (<code>dkp-4276351</code>) یا لینک کامل محصول را وارد کنید<br>
                • <b>سایر سایت‌ها:</b> حتماً <b>لینک مستقیم محصول</b> را وارد کنید — نه لینک دسته‌بندی یا صفحه اصلی<br>
                • <b>نکته مهم:</b> برای هر محصول، یک لینک جداگانه وارد کنید (دانه‌به‌دانه)
            </p>
        </div>
        
        <div class="ps-box">
            <h3>📥 لینک محصول</h3>
            <table class="form-table">
                <tr><th>لینک محصول</th><td><input id="ps-url" class="large-text" dir="ltr" placeholder="https://www.digikala.com/product/dkp-4276351/  یا  https://any-shop.com/product/..."></td></tr>
                <tr><th>تنظیمات ذخیره</th><td><label><input type="checkbox" id="ps-publish" checked> انتشار</label> <label><input type="checkbox" id="ps-images" checked> تصاویر</label> <label><input type="checkbox" id="ps-cats" checked> دسته‌بندی خودکار</label></td></tr>
                <tr><th>ضریب قیمت</th><td><input type="number" id="ps-mult" value="1" step="0.1" style="width:70px;"> <span style="color:#94a3b8;font-size:13px;">(۱ = قیمت اصلی، ۱.۲ = ۲۰٪ افزایش)</span></td></tr>
            </table>
            <p style="margin-top:20px;"><button id="btn-preview" class="button button-large">👁️ پیش‌نمایش</button> <button id="btn-import" class="button button-primary button-large">⬇️ ذخیره در ووکامرس</button></p>
        </div>
        <div id="ps-output"></div>
        <?php ps_footer_html(); ?>
    </div>
    <?php
}

function ps_category() {
    ?>
    <div class="wrap ps-wrap">
        <?php ps_header_html('اسکرپ دسته‌بندی', 'تمام محصولات یک دسته‌بندی را به‌صورت گروهی استخراج کنید', '📁'); ?>
        <div class="ps-box">
            <h3>🔍 اطلاعات دسته‌بندی</h3>
            <table class="form-table">
                <tr><th>لینک دسته‌بندی</th><td><input id="ps-cat-url" class="large-text" dir="ltr" placeholder="https://www.digikala.com/search/category-mobile-phone/"></td></tr>
                <tr><th>تعداد محصولات</th><td><input type="number" id="ps-cat-limit" value="20" min="1" max="50" style="width:70px;"> <span style="color:#94a3b8;font-size:13px;">(حداکثر ۵۰)</span></td></tr>
                <tr><th>تنظیمات ذخیره</th><td><label><input type="checkbox" id="ps-cat-publish" checked> انتشار</label> <label><input type="checkbox" id="ps-cat-images" checked> تصاویر</label> <label><input type="checkbox" id="ps-cat-cats" checked> دسته‌بندی خودکار</label></td></tr>
                <tr><th>ضریب قیمت</th><td><input type="number" id="ps-cat-mult" value="1" step="0.1" style="width:70px;"></td></tr>
            </table>
            <p style="margin-top:20px;"><button id="btn-scan" class="button button-large">🔍 اسکن دسته‌بندی</button> <button id="btn-bulk" class="button button-primary button-large" disabled>⬇️ ذخیره انتخاب‌شده‌ها</button></p>
        </div>
        <div id="ps-cat-output"></div><div id="ps-cat-list"></div>
        <?php ps_footer_html(); ?>
    </div>
    <?php
}

function ps_history() {
    global $wpdb;
    $items = $wpdb->get_results("SELECT p.ID, p.post_title, p.post_date, pm.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON p.ID=pm.post_id AND pm.meta_key='_ps_digikala_id' WHERE p.post_type='product' ORDER BY p.post_date DESC LIMIT 50");
    ?>
    <div class="wrap ps-wrap">
        <?php ps_header_html('تاریخچه اسکرپ', 'آخرین محصولات وارد شده به ووکامرس', '📋'); ?>
        <div class="ps-box">
            <?php if (empty($items)): ?>
                <div class="ps-empty">
                    <div class="ps-empty-icon">📦</div>
                    <p class="ps-empty-text">هنوز محصولی وارد نشده است</p>
                    <p class="ps-empty-hint">برای شروع، به صفحه <a href="<?php echo admin_url('admin.php?page=ps-product'); ?>">اسکرپ محصول</a> بروید.</p>
                </div>
            <?php else: ?>
                <table class="widefat"><thead><tr><th>عنوان محصول</th><th>منبع</th><th>تاریخ وارد کردن</th><th>عملیات</th></tr></thead><tbody>
                <?php foreach ($items as $i): 
                    $src_type = get_post_meta($i->ID, '_ps_source_type', true);
                    $src_url = get_post_meta($i->ID, '_ps_source_url', true);
                    $src_label = $src_type === 'digikala' ? 'دیجی‌کالا' : ($src_type === 'woocommerce' ? 'ووکامرس' : ($src_type === 'json-ld' ? 'JSON-LD' : ($src_type === 'opengraph' ? 'Open Graph' : ($src_type === 'microdata' ? 'Microdata' : ($src_type === 'generic' ? 'عمومی' : ($src_type ?: 'نامشخص'))))));
                ?>
                    <tr>
                        <td><b><?php echo esc_html($i->post_title); ?></b></td>
                        <td>
                            <span class="ps-badge ps-badge-info"><?php echo esc_html($src_label); ?></span>
                            <?php if ($src_url): ?><br><a href="<?php echo esc_url($src_url); ?>" target="_blank" style="font-size:11px;color:#94a3b8;">🔗 لینک منبع</a><?php endif; ?>
                        </td>
                        <td><?php echo date_i18n('Y/m/d H:i', strtotime($i->post_date)); ?></td>
                        <td><a href="<?php echo admin_url('post.php?post='.$i->ID.'&action=edit'); ?>" target="_blank" class="button button-small">✏️ ویرایش</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
        </div>
        <?php ps_footer_html(); ?>
    </div>
    <?php
}

function ps_settings() {
    if (isset($_POST['ps_save']) && check_admin_referer('ps_settings')) {
        update_option('ps_timeout', intval($_POST['timeout']));
        echo '<div class="notice notice-success"><p>✅ تنظیمات با موفقیت ذخیره شد.</p></div>';
    }
    ?>
    <div class="wrap ps-wrap">
        <?php ps_header_html('تنظیمات و تست', 'پیکربندی سیستم و تست اتصال به API دیجی‌کالا', '⚙️'); ?>
        <div class="ps-box"><h3>💾 تنظیمات عمومی</h3><form method="post"><?php wp_nonce_field('ps_settings'); ?>
            <table class="form-table">
                <tr><th>تایم‌اوت (ثانیه)</th><td><input name="timeout" value="<?php echo get_option('ps_timeout',30); ?>" type="number" style="width:70px;"> <span style="color:#94a3b8;font-size:13px;">زمان انتظار برای هر درخواست</span></td></tr>
            </table>
            <p style="margin-top:20px;"><button type="submit" name="ps_save" class="button button-primary">💾 ذخیره تنظیمات</button></p>
        </form></div>
        
        <div class="ps-box"><h3>🔧 تست API چندلایه</h3>
            <p style="margin-bottom:12px;color:#64748b;">برای اطمینان از عملکرد سیستم، یک شناسه محصول وارد کرده و همه ۴ روش دریافت را تست کنید:</p>
            <p>شناسه محصول (dkp): <input id="ps-test-dkp" value="11635822" style="width:100px;"> 
            <button id="btn-test" class="button button-primary">🧪 تست همه روش‌ها</button></p>
            <div id="ps-test-output"></div>
        </div>
        
        <div class="ps-box"><h3>📋 اطلاعات سیستم</h3>
            <table class="widefat" style="max-width:450px;">
                <tr><th>افزونه cURL</th><td><?php echo function_exists('curl_init')?'<span class="ps-badge ps-badge-success">✅ فعال</span>':'<span class="ps-badge ps-badge-danger">❌ غیرفعال</span>'; ?></td></tr>
                <tr><th>نسخه PHP</th><td><code><?php echo phpversion(); ?></code></td></tr>
                <tr><th>حافظه PHP</th><td><code><?php echo ini_get('memory_limit'); ?></code></td></tr>
                <tr><th>ووکامرس</th><td><?php echo class_exists('WooCommerce')?'<span class="ps-badge ps-badge-success">✅ '.WC_VERSION.'</span>':'<span class="ps-badge ps-badge-danger">❌ نصب نیست</span>'; ?></td></tr>
            </table>
        </div>
        <?php ps_footer_html(); ?>
    </div>
    <?php
}

function ps_footer_html() {
    ?><div class="ps-footer"><p>🚀 توسعه‌یافته توسط <a href="https://arvix.ir" target="_blank"><b>تیم آرویکس</b></a> | © <?php echo date('Y'); ?> | نسخه <?php echo PS_VERSION; ?></p></div><?php
}
