/**
 * Product Scraper Pro v3.0.0
 * Arvix Team - arvix.ir
 * (logic unchanged - only output HTML styled for new UI)
 */
jQuery(function($) {
    
    function fmt(n) {
        return n ? parseInt(n).toLocaleString('fa-IR') : '۰';
    }
    
    // ==========================================
    // تست همه روش‌ها
    // ==========================================
    $('#btn-test').on('click', function() {
        var btn = $(this), dkp = $('#ps-test-dkp').val().trim();
        btn.prop('disabled', true).html('⏳ تست ۴ روش... <span class="ps-spinner"></span>');
        $('#ps-test-output').html('<div class="notice notice-info"><p>⏳ در حال تست روش‌های مختلف ضد بلاک...</p></div>');
        
        $.post(PS.ajax, { action: 'ps_test', nonce: PS.nonce, dkp: dkp })
        .done(function(r) {
            if (r.success) $('#ps-test-output').html('<div class="notice notice-success"><p>✅ ' + r.data + '</p></div>');
            else $('#ps-test-output').html('<div class="notice notice-error"><p>❌ ' + r.data + '</p><p style="margin-top:8px;font-size:13px;">برای بررسی لاگ: <code>wp-content/debug.log</code></p></div>');
        })
        .fail(function() { $('#ps-test-output').html('<div class="notice notice-error"><p>❌ خطای ارتباط با سرور</p></div>'); })
        .always(function() { btn.prop('disabled', false).text('🧪 تست همه روش‌ها'); });
    });
    
    // ==========================================
    // پیش‌نمایش محصول
    // ==========================================
    $('#btn-preview').on('click', function() {
        var url = $('#ps-url').val().trim();
        if (!url) { alert('لینک را وارد کنید'); return; }
        
        var btn = $(this);
        btn.prop('disabled', true).html('⏳ تلاش... <span class="ps-spinner"></span>');
        $('#ps-output').html('<div class="notice notice-info"><p>⏳ در حال دریافت محصول از سایت... (تشخیص خودکار روش مناسب)</p></div>');
        
        $.post(PS.ajax, { action: 'ps_preview', nonce: PS.nonce, url: url })
        .done(function(r) {
            if (r.success) {
                var d = r.data;
                var srcLabel = {'digikala':'دیجی‌کالا','woocommerce':'ووکامرس','json-ld':'JSON-LD','opengraph':'Open Graph','microdata':'Microdata','generic':'عمومی'}[d.source_type] || d.source_type || 'نامشخص';
                var h = '<div class="ps-box ps-preview"><h3>✅ محصول یافت شد</h3>';
                h += '<table class="widefat">';
                h += '<tr><th style="width:140px;">عنوان</th><td><b style="font-size:15px;color:#1e293b;">' + d.title + '</b></td></tr>';
                h += '<tr><th>منبع</th><td><span class="ps-badge ps-badge-info">' + srcLabel + '</span> ' + (d.source_url ? '<a href="'+d.source_url+'" target="_blank" style="font-size:12px;color:#6366f1;margin-right:8px;">🔗 مشاهده در سایت منبع</a>' : '') + '</td></tr>';
                if (d.methods_used && d.methods_used.length > 1) {
                    h += '<tr><th>روش‌های استفاده‌شده</th><td>' + d.methods_used.map(function(m){return '<span class="ps-badge ps-badge-success" style="margin:2px;">'+m+'</span>';}).join(' ') + '<br><small style="color:#94a3b8;">داده‌ها از چند منبع ترکیب شدند</small></td></tr>';
                }
                if (d.sale_price > 0) {
                    h += '<tr><th>قیمت فروش</th><td><b style="color:#10b981;font-size:16px;">' + fmt(d.sale_price) + ' تومان</b></td></tr>';
                    if (d.price > d.sale_price) h += '<tr><th>قیمت اصلی</th><td><del style="color:#94a3b8;">' + fmt(d.price) + ' تومان</del> <span class="ps-badge ps-badge-success">' + Math.round((1 - d.sale_price/d.price) * 100) + '% تخفیف</span></td></tr>';
                } else {
                    h += '<tr><th>قیمت</th><td><span style="color:#94a3b8;">قیمت استخراج نشد — ممکن است سایت منبع قیمت را با JavaScript نمایش دهد یا ضد بلاک داشته باشد</span></td></tr>';
                }
                if (d.images && d.images.length) { h += '<tr><th>تصاویر (' + d.images.length + ')</th><td>'; d.images.slice(0,4).forEach(function(i){ h += '<img src="'+i+'" style="width:60px;height:60px;object-fit:cover;margin:3px;">'; }); h += '</td></tr>'; }
                if (d.description) h += '<tr><th>توضیحات</th><td style="max-height:80px;overflow:hidden;font-size:13px;color:#64748b;">' + (d.description.length > 200 ? d.description.substring(0,200) + '...' : d.description) + '</td></tr>';
                if (d.categories && d.categories.length) h += '<tr><th>دسته‌بندی</th><td>' + d.categories.map(function(c){return '<span class="ps-badge ps-badge-info">'+c+'</span>';}).join(' ') + '</td></tr>';
                h += '</table></div>';
                $('#ps-output').html(h);
            } else {
                $('#ps-output').html('<div class="notice notice-error"><p>' + r.data + '</p></div>');
            }
        })
        .fail(function() { $('#ps-output').html('<div class="notice notice-error"><p>❌ خطای ارتباط با سرور</p></div>'); })
        .always(function() { btn.prop('disabled', false).text('👁️ پیش‌نمایش'); });
    });
    
    // ==========================================
    // ذخیره تکی
    // ==========================================
    $('#btn-import').on('click', function() {
        var url = $('#ps-url').val().trim();
        if (!url) { alert('لینک را وارد کنید'); return; }
        if (PS.wc !== '1') { alert('ووکامرس فعال نیست!'); return; }
        
        var btn = $(this);
        btn.prop('disabled', true).html('⏳ ذخیره... <span class="ps-spinner"></span>');
        
        $.post(PS.ajax, { action: 'ps_import', nonce: PS.nonce, url: url, publish: $('#ps-publish').is(':checked')?1:0, images: $('#ps-images').is(':checked')?1:0, cats: $('#ps-cats').is(':checked')?1:0, mult: $('#ps-mult').val() })
        .done(function(r) {
            if (r.success) $('#ps-output').html('<div class="ps-box" style="background:linear-gradient(135deg,#ecfdf5,#d1fae5);border-color:#a7f3d0;"><h3 style="color:#065f46;">✅ محصول با موفقیت ذخیره شد!</h3><p style="font-size:15px;margin:8px 0;"><b>'+r.data.title+'</b></p><p><a href="'+r.data.edit+'" class="button button-primary" target="_blank">✏️ ویرایش محصول</a></p></div>'); else $('#ps-output').html('<div class="notice notice-error"><p>❌ '+r.data+'</p></div>');
        })
        .fail(function() { $('#ps-output').html('<div class="notice notice-error"><p>❌ خطای ارتباط با سرور</p></div>'); })
        .always(function() { btn.prop('disabled', false).text('⬇️ ذخیره در ووکامرس'); });
    });
    
    // ==========================================
    // اسکن دسته‌بندی
    // ==========================================
    var scanned = [];
    
    $('#btn-scan').on('click', function() {
        var url = $('#ps-cat-url').val().trim();
        if (!url) { alert('لینک را وارد کنید'); return; }
        
        var btn = $(this);
        btn.prop('disabled', true).html('⏳ اسکن... <span class="ps-spinner"></span>');
        $('#ps-cat-output').html('<div class="notice notice-info"><p>⏳ در حال دریافت محصولات دسته‌بندی...</p></div>');
        $('#ps-cat-list').empty();
        scanned = [];
        
        $.post(PS.ajax, { action: 'ps_scan', nonce: PS.nonce, url: url, limit: $('#ps-cat-limit').val() })
        .done(function(r) {
            if (r.success) {
                scanned = r.data.products;
                $('#ps-cat-output').html('<div class="notice notice-success"><p>✅ <b>' + r.data.count + '</b> محصول در این دسته‌بندی یافت شد.</p></div>');
                
                var h = '<table class="widefat"><thead><tr><th style="width:40px;"><input type="checkbox" id="chk-all" checked></th><th style="width:60px;">تصویر</th><th>عنوان محصول</th><th>قیمت</th></tr></thead><tbody>';
                scanned.forEach(function(p) {
                    h += '<tr><td style="text-align:center;"><input type="checkbox" class="chk" value="'+p.id+'" checked></td>';
                    h += '<td>' + (p.image ? '<img src="'+p.image+'" style="width:45px;height:45px;border-radius:8px;object-fit:cover;">' : '<div style="width:45px;height:45px;border-radius:8px;background:#f1f5f9;display:flex;align-items:center;justify-content:center;font-size:20px;">📦</div>') + '</td>';
                    h += '<td><b>'+p.title+'</b></td><td><span style="color:#10b981;font-weight:600;">'+fmt(p.price)+' ت</span></td></tr>';
                });
                h += '</tbody></table>';
                $('#ps-cat-list').html('<div class="ps-box"><h3>📋 لیست محصولات یافت شده</h3>'+h+'</div>');
                $('#btn-bulk').prop('disabled', false);
                
                $('#chk-all').on('change', function() { $('.chk').prop('checked', this.checked); });
            } else {
                $('#ps-cat-output').html('<div class="notice notice-error"><p>❌ ' + r.data + '</p></div>');
                $('#btn-bulk').prop('disabled', true);
            }
        })
        .fail(function() { $('#ps-cat-output').html('<div class="notice notice-error"><p>❌ خطای ارتباط با سرور</p></div>'); })
        .always(function() { btn.prop('disabled', false).text('🔍 اسکن دسته‌بندی'); });
    });
    
    // ==========================================
    // ذخیره گروهی
    // ==========================================
    $('#btn-bulk').on('click', function() {
        var ids = [];
        $('.chk:checked').each(function() { ids.push($(this).val()); });
        if (!ids.length) { alert('محصولی انتخاب نشده'); return; }
        if (PS.wc !== '1') { alert('ووکامرس فعال نیست!'); return; }
        if (!confirm(ids.length + ' محصول ذخیره شود؟')) return;
        
        var btn = $(this);
        btn.prop('disabled', true).html('⏳ ' + ids.length + ' محصول... <span class="ps-spinner"></span>');
        
        $.post(PS.ajax, { action: 'ps_bulk', nonce: PS.nonce, ids: ids, publish: $('#ps-cat-publish').is(':checked')?1:0, images: $('#ps-cat-images').is(':checked')?1:0, cats: $('#ps-cat-cats').is(':checked')?1:0, mult: $('#ps-cat-mult').val() })
        .done(function(r) {
            if (r.success) {
                var h = '<div class="ps-box" style="background:linear-gradient(135deg,#ecfdf5,#d1fae5);border-color:#a7f3d0;"><h3 style="color:#065f46;">✅ عملیات گروهی تکمیل شد</h3><p style="font-size:15px;margin:8px 0 16px;"><span class="ps-badge ps-badge-success">'+r.data.ok+' موفق</span> <span class="ps-badge ps-badge-danger">'+r.data.fail+' ناموفق</span></p><ul style="list-style:none;padding:0;">';
                r.data.results.forEach(function(i) { h += '<li style="padding:8px 0;border-bottom:1px solid #e2e8f0;">' + (i.ok ? '✅ <b>'+i.title+'</b> <a href="post.php?post='+i.pid+'&action=edit" class="button button-small" target="_blank">ویرایش</a>' : '❌ <span style="color:#94a3b8;">#'+i.id+'</span>: '+i.msg) + '</li>'; });
                h += '</ul></div>';
                $('#ps-cat-output').html(h);
                $('#ps-cat-list').empty();
                scanned = [];
            } else {
                $('#ps-cat-output').html('<div class="notice notice-error"><p>❌ ' + r.data + '</p></div>');
            }
        })
        .fail(function() { $('#ps-cat-output').html('<div class="notice notice-error"><p>❌ خطای ارتباط با سرور</p></div>'); })
        .always(function() { btn.prop('disabled', true); });
    });
    
});
