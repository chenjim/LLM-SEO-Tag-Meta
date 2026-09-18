document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var cfg = window.LLMSEOTagMeta || {};
    var adminUrl = cfg.adminUrl || '';
    var actionBase = cfg.actionBase || '';
    var token = cfg.token || '';
    var config = cfg.config || {};

    function escapeHtml(s) {
        return String(s).replace(/[&<>\"']/g, function (m) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;','\'':'&#39;'}[m];
        });
    }

    function post(action, data) {
        var body = new URLSearchParams(data || {});
        body.set('do', action);
        body.set('_token', token);
        return fetch(actionBase + '/action/llm-seo-tag-meta', {
            method: 'POST',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            body: body
        }).then(function (r) { return r.json(); });
    }

    function get(action, params) {
        var q = new URLSearchParams(params || {});
        q.set('do', action);
        return fetch(actionBase + '/action/llm-seo-tag-meta?' + q.toString(), {
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(function (r) { return r.json(); });
    }

    // ====== DOM refs ======
    var el = function (id) { return document.getElementById(id); };
    var statusBar = el('llm-seo-status');
    var batchStatus = el('llm-seo-batch-status');
    var tableBody = document.querySelector('#llm-seo-table tbody');
    var filterTag = el('llm-seo-filter-tag');
    var filterMeta = el('llm-seo-filter-meta');
    var filterQuality = el('llm-seo-filter-quality');
    var searchInput = el('llm-seo-search');
    var checkAll = el('llm-seo-check-all');
    var progress = el('llm-seo-progress');
    var progressBar = el('llm-seo-progress-bar');

    function setProg(pct, done, total) {
        if (pct > 0) { progress.classList.add('active'); }
        else { progress.classList.remove('active'); }
        progressBar.style.width = pct + '%';
        progressBar.textContent = done != null && total != null ? done + '/' + total : pct + '%';
    }

    function setStatus(elRef, text, cls) {
        if (!elRef) return;
        elRef.textContent = text;
        elRef.className = 'llm-seo-status ' + (cls || '');
    }

    // ====== Stats ======
    function loadStats() {
        get('stats').then(function (res) {
            if (res.ok && res.stats) {
                document.querySelectorAll('.llm-seo-stats strong').forEach(function (el) {
                    var k = el.dataset.key;
                    if (k && res.stats[k] !== undefined) el.textContent = res.stats[k];
                });
            }
        }).catch(function () {});
    }

    if (cfg.initialStats) {
        document.querySelectorAll('.llm-seo-stats strong').forEach(function (el) {
            var k = el.dataset.key;
            if (k && cfg.initialStats[k] !== undefined) el.textContent = cfg.initialStats[k];
        });
    }
    loadStats();

    // ====== Validate / Sync ======
    el('llm-seo-validate').addEventListener('click', function () {
        var btn = this;
        btn.disabled = true;
        setStatus(statusBar, '校验中...');
        get('validate_config').then(function (res) {
            if (res.ok) setStatus(statusBar, '配置有效', 'success');
            else setStatus(statusBar, '无效: ' + (res.error || ''), 'error');
        }).catch(function () {
            setStatus(statusBar, '请求失败', 'error');
        }).finally(function () { btn.disabled = false; });
    });

    // ====== Table ======
    function renderPosts(posts) {
        if (!tableBody) return;
        tableBody.innerHTML = '';
        if (!posts || !posts.length) {
            tableBody.innerHTML = '<tr><td colspan="3" class="none">' + escapeHtml('没有文章') + '</td></tr>';
            return;
        }
        posts.forEach(function (p) {
            var tr = document.createElement('tr');
            tr.dataset.cid = p.cid;
            tr.dataset.hasDesc = p.has_description ? '1' : '0';
            tr.dataset.hasTags = p.has_tags ? '1' : '0';

            var editUrl = adminUrl + 'write-post.php?cid=' + p.cid;
            var previewUrl = p.preview_url || '';

            var qualityBadge = '';
            if (p.tag_quality) {
                var qc = p.tag_quality === 'high' ? 'llm-seo-q-high' : (p.tag_quality === 'medium' ? 'llm-seo-q-medium' : 'llm-seo-q-low');
                qualityBadge = ' <span class="llm-seo-q-badge ' + qc + '" title="' + escapeHtml(p.tag_reason || '') + '">' + escapeHtml(p.tag_quality) + '</span>';
            }

            var tagsHtml = p.has_tags
                ? '<div class="llm-seo-row-tags"><span class="llm-seo-row-label">标签:</span> ' + escapeHtml(p.tags.join(', ')) + '</div>'
                : '<div class="llm-seo-row-tags llm-seo-row-empty"><span class="llm-seo-row-label">标签:</span> -</div>';

            var metaHtml = p.has_description
                ? '<div class="llm-seo-row-meta"><span class="llm-seo-row-label">Meta:</span> ' + escapeHtml(p.description_preview || '') + '</div>'
                : '<div class="llm-seo-row-meta llm-seo-row-empty"><span class="llm-seo-row-label">Meta:</span> -</div>';

            var titleHtml = '<div class="llm-seo-row-title">'
                + '<strong>' + escapeHtml(p.title || '') + '</strong>';
            if (p.status === 'hidden') {
                titleHtml += ' <span class="llm-seo-status-badge" title="' + escapeHtml('隐藏文章') + '">' + escapeHtml('隐藏') + '</span>';
            }
            titleHtml += ' <span class="llm-seo-row-links">'
                + '<a href="' + escapeHtml(editUrl) + '">编辑</a>';
            if (previewUrl) {
                titleHtml += ' | <a href="' + escapeHtml(previewUrl) + '" target="_blank">预览</a>';
            }
            titleHtml += '</span>'
                + qualityBadge
                + '</div>';

            var actionsHtml = '<div class="llm-seo-actions">';
            actionsHtml += '<button type="button" class="btn btn-xs llm-seo-btn-tag" data-cid="'
                + p.cid + '">' + (p.has_tags ? escapeHtml('重新生成标签') : escapeHtml('生成标签')) + '</button>';
            actionsHtml += '<button type="button" class="btn btn-xs llm-seo-btn-meta" data-cid="'
                + p.cid + '">' + (p.has_description ? escapeHtml('重新生成Meta') : escapeHtml('生成Meta')) + '</button>';
            actionsHtml += ' <span class="llm-seo-status"></span>';
            actionsHtml += '</div>';

            tr.innerHTML = '<td class="llm-seo-check-col"><input type="checkbox" class="llm-seo-row-check" value="'
                + p.cid + '"></td>'
                + '<td class="llm-seo-content-col">' + titleHtml + tagsHtml + metaHtml + '</td>'
                + '<td class="llm-seo-actions-col">' + actionsHtml + '</td>';
            tableBody.appendChild(tr);
        });

        bindGenBtns();
    }

    var currentPage = 1;

    function loadPosts(page) {
        page = page || currentPage;
        if (page < 1) page = 1;
        currentPage = page;
        var p = {
            tag: filterTag ? filterTag.value : 'all',
            meta: filterMeta ? filterMeta.value : 'all',
            quality: filterQuality ? filterQuality.value : 'all',
            q: searchInput ? (searchInput.value || '').trim() : '',
            page: page
        };
        get('get_meta_posts', p).then(function (res) {
            if (res.ok) {
                renderPosts(res.posts);
                renderPagination(res);
            }
        }).catch(function () {});
    }

    function renderPagination(res) {
        var pg = el('llm-seo-pagination');
        if (!pg) return;
        var totalPages = res.totalPages || 1;
        var page = res.page || 1;
        if (totalPages <= 1) { pg.innerHTML = ''; return; }

        var html = '<span class="llm-seo-pg-item">共 ' + res.total + ' 篇</span>';
        if (page > 1) {
            html += '<a class="llm-seo-pg-link" data-page="1">首页</a>';
            html += '<a class="llm-seo-pg-link" data-page="' + (page - 1) + '">上一页</a>';
        }
        for (var i = 1; i <= totalPages; i++) {
            if (i === page) {
                html += '<span class="llm-seo-pg-current">' + i + '</span>';
            } else {
                html += '<a class="llm-seo-pg-link" data-page="' + i + '">' + i + '</a>';
            }
        }
        if (page < totalPages) {
            html += '<a class="llm-seo-pg-link" data-page="' + (page + 1) + '">下一页</a>';
            html += '<a class="llm-seo-pg-link" data-page="' + totalPages + '">末页</a>';
        }
        pg.innerHTML = html;

        pg.querySelectorAll('.llm-seo-pg-link').forEach(function (a) {
            a.addEventListener('click', function () { loadPosts(parseInt(this.dataset.page, 10)); });
        });
    }

    var searchTimer = null;
    function debounceSearch() {
        if (searchTimer) clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { loadPosts(1); }, 300);
    }

    if (filterTag) filterTag.addEventListener('change', function () { loadPosts(1); });
    if (filterMeta) filterMeta.addEventListener('change', function () { loadPosts(1); });
    if (filterQuality) filterQuality.addEventListener('change', function () { loadPosts(1); });
    if (searchInput) {
        searchInput.addEventListener('input', debounceSearch);
        searchInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                if (searchTimer) clearTimeout(searchTimer);
                loadPosts(1);
            }
        });
    }
    if (checkAll) checkAll.addEventListener('change', function () {
        var c = checkAll.checked;
        document.querySelectorAll('.llm-seo-row-check').forEach(function (cb) { cb.checked = c; });
    });

    // ====== Single gen ======
    function bindGenBtns() {
        document.querySelectorAll('.llm-seo-btn-tag').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var cid = parseInt(btn.dataset.cid, 10);
                generateTag(cid, btn);
            });
        });
        document.querySelectorAll('.llm-seo-btn-meta').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var cid = parseInt(btn.dataset.cid, 10);
                generateMeta(cid, btn);
            });
        });
    }

    function generateTag(cid, btn) {
        if (btn) { btn.disabled = true; btn.textContent = '生成中...'; }
        return post('generate_tags', {cid: cid}).then(function (res) {
            var row = document.querySelector('tr[data-cid=\"' + cid + '\"]');
            if (res.ok && row) {
                row.dataset.hasTags = '1';
                var tagDiv = row.querySelector('.llm-seo-row-tags');
                if (tagDiv && res.tags) {
                    tagDiv.innerHTML = '<span class="llm-seo-row-label">标签:</span> ' + escapeHtml(res.tags.join(', '));
                    tagDiv.className = 'llm-seo-row-tags';
                }
                var q = res.quality || '';
                var titleDiv = row.querySelector('.llm-seo-row-title');
                if (titleDiv && q) {
                    var oldBadge = titleDiv.querySelector('.llm-seo-q-badge');
                    if (oldBadge) oldBadge.remove();
                    var badge = document.createElement('span');
                    badge.className = 'llm-seo-q-badge llm-seo-q-' + q;
                    badge.title = res.reason || '';
                    badge.textContent = q;
                    titleDiv.appendChild(badge);
                }
                setRowStatus(row, '已生成', 'success');
                if (btn) btn.textContent = '重新生成标签';
            } else {
                setRowStatus(row, (res && res.error) || '失败', 'error');
                if (btn) btn.textContent = '重试';
            }
        }).catch(function () {
            if (btn) btn.textContent = '重试';
        }).finally(function () { if (btn) btn.disabled = false; loadStats(); });
    }

    function generateMeta(cid, btn) {
        if (btn) { btn.disabled = true; btn.textContent = '生成中...'; }
        return post('generate_meta', {cid: cid, persist: 1}).then(function (res) {
            var row = document.querySelector('tr[data-cid=\"' + cid + '\"]');
            if (res.ok && row) {
                row.dataset.hasDesc = '1';
                var metaDiv = row.querySelector('.llm-seo-row-meta');
                if (metaDiv && res.description) {
                    metaDiv.innerHTML = '<span class="llm-seo-row-label">Meta:</span> ' + escapeHtml(res.description);
                    metaDiv.className = 'llm-seo-row-meta';
                }
                setRowStatus(row, '已生成', 'success');
                if (btn) btn.textContent = '重新生成Meta';
            } else {
                setRowStatus(row, (res && res.error) || '失败', 'error');
                if (btn) btn.textContent = '重试';
            }
        }).catch(function () {
            if (btn) btn.textContent = '重试';
        }).finally(function () { if (btn) btn.disabled = false; loadStats(); });
    }

    function setRowStatus(row, text, cls) {
        if (!row) return;
        var span = row.querySelector('.llm-seo-status');
        if (span) { span.textContent = text; span.className = 'llm-seo-status ' + (cls || ''); }
    }

    // ====== Batch gen ======
    var batchRunning = false;

    var batchTagBtn = el('llm-seo-batch-tags');
    var batchMetaBtn = el('llm-seo-batch-meta');

    function setBatchBtns(disabled) {
        if (batchTagBtn) batchTagBtn.disabled = disabled;
        if (batchMetaBtn) batchMetaBtn.disabled = disabled;
    }

    function runBatch(action, cids, label) {
        if (batchRunning) {
            setStatus(batchStatus, '另一批任务执行中，请等待', 'error');
            return;
        }
        var total = cids.length;
        if (!total) { setStatus(batchStatus, '请先选择文章', 'error'); return; }
        batchRunning = true;
        setBatchBtns(true);
        var finished = 0, idx = 0;
        var concurrency = Math.max(1, Math.min(5, config.meta_batch_concurrency || 3));
        var interval = config.batch_interval_ms || 800;
        var postFn = action === 'generate_meta'
            ? function (cid) { return post('generate_meta', {cid: cid, persist: 1}); }
            : function (cid) { return post('generate_tags', {cid: cid}); };
        var btnClass = action === 'generate_meta' ? '.llm-seo-btn-meta' : '.llm-seo-btn-tag';

        setStatus(batchStatus, label + '中...', '');

        function spawn() {
            if (idx >= total) return;
            var cid = cids[idx++];
            var btn = document.querySelector('tr[data-cid=\"' + cid + '\"] ' + btnClass);
            var row = document.querySelector('tr[data-cid=\"' + cid + '\"]');
            if (btn) { btn.disabled = true; btn.textContent = '生成中...'; }

            postFn(cid).then(function (res) {
                finished++;
                setProg(Math.round(finished / total * 100), finished, total);
                if (res.ok && row) {
                    if (action === 'generate_meta') {
                        row.dataset.hasDesc = '1';
                        var mc = row.querySelector('.llm-seo-row-meta');
                        if (mc && res.description) {
                            mc.innerHTML = '<span class="llm-seo-row-label">Meta:</span> ' + escapeHtml(res.description);
                            mc.className = 'llm-seo-row-meta';
                        }
                        if (btn) { btn.textContent = '重新生成Meta'; btn.disabled = false; }
                    } else {
                        row.dataset.hasTags = '1';
                        var tc = row.querySelector('.llm-seo-row-tags');
                        if (tc && res.tags) {
                            tc.innerHTML = '<span class="llm-seo-row-label">标签:</span> ' + escapeHtml(res.tags.join(', '));
                            tc.className = 'llm-seo-row-tags';
                        }
                        var q = res.quality || '';
                        var titleDiv = row.querySelector('.llm-seo-row-title');
                        if (titleDiv && q) {
                            var oldBadge = titleDiv.querySelector('.llm-seo-q-badge');
                            if (oldBadge) oldBadge.remove();
                            var badge = document.createElement('span');
                            badge.className = 'llm-seo-q-badge llm-seo-q-' + q;
                            badge.title = res.reason || '';
                            badge.textContent = q;
                            titleDiv.appendChild(badge);
                        }
                        if (btn) { btn.textContent = '重新生成标签'; btn.disabled = false; }
                    }
                    setRowStatus(row, '', 'success');
                } else {
                    setRowStatus(row, (res && res.error) || '', 'error');
                    if (btn) { btn.textContent = '重试'; btn.disabled = false; }
                }
                if (finished === total) {
                    setProg(0);
                    setStatus(batchStatus, '完成: ' + finished + '/' + total, 'success');
                    batchRunning = false;
                    setBatchBtns(false);
                    loadStats();
                }
                spawn();
            }).catch(function () {
                finished++;
                setProg(Math.round(finished / total * 100), finished, total);
                if (btn) btn.textContent = '重试';
                if (btn) btn.disabled = false;
                if (finished === total) {
                    setProg(0);
                    setStatus(batchStatus, '完成: ' + finished + '/' + total + '，部分失败', 'error');
                    batchRunning = false;
                    setBatchBtns(false);
                    loadStats();
                }
                spawn();
            });
        }

        for (var i = 0; i < Math.min(concurrency, total); i++) {
            setTimeout(spawn, i * interval);
        }
    }

    function getChecked() {
        var c = [];
        document.querySelectorAll('.llm-seo-row-check:checked').forEach(function (cb) {
            c.push(parseInt(cb.value, 10));
        });
        return c;
    }

    el('llm-seo-batch-tags').addEventListener('click', function () {
        var cids = getChecked();
        if (!cids.length) { setStatus(batchStatus, '请先选择文章', 'error'); return; }
        runBatch('generate_tags', cids, '批量生成标签');
    });

    el('llm-seo-batch-meta').addEventListener('click', function () {
        var cids = getChecked();
        if (!cids.length) { setStatus(batchStatus, '请先选择文章', 'error'); return; }
        runBatch('generate_meta', cids, '批量生成Meta');
    });

    // ====== Initial load ======
    loadPosts();
});
