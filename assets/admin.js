document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    const cfg = window.LLMSEOTagMeta || {};
    const actionUrl = cfg.actionUrl || '';
    const token = cfg.token || '';
    const config = cfg.config || { tag_batch_size: 2, meta_batch_concurrency: 3, batch_interval_ms: 800 };

    function buildQuery(action, params) {
        const q = new URLSearchParams(params || {});
        q.set('do', action);
        return q.toString();
    }

    function get(action, params) {
        return fetch(actionUrl + '?' + buildQuery(action, params), {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (r) { return r.json(); });
    }

    function post(action, data) {
        const body = new URLSearchParams(data || {});
        body.set('do', action);
        body.set('_token', token);
        return fetch(actionUrl, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        }).then(function (r) { return r.json(); });
    }

    function renderStats(stats) {
        if (!stats) return;
        document.querySelectorAll('#llm-seo-stats .llm-seo-card-value').forEach(function (el) {
            const key = el.dataset.key;
            if (key && stats[key] !== undefined) {
                el.textContent = stats[key];
            }
        });
    }

    function loadStats() {
        get('stats').then(function (res) {
            if (res.ok && res.stats) renderStats(res.stats);
        }).catch(function (e) { console.error('loadStats', e); });
    }

    // Tabs
    document.querySelectorAll('.llm-seo-tab').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const tab = btn.dataset.tab;
            document.querySelectorAll('.llm-seo-tab').forEach(function (b) { b.classList.remove('active'); });
            document.querySelectorAll('.llm-seo-panel').forEach(function (p) { p.classList.remove('active'); });
            btn.classList.add('active');
            document.getElementById('llm-seo-tab-' + tab).classList.add('active');
            if (tab === 'meta') loadMetaPosts();
        });
    });

    // Overview
    const syncBtn = document.getElementById('llm-seo-sync-posts');
    const validateBtn = document.getElementById('llm-seo-validate-config');
    const overviewStatus = document.getElementById('llm-seo-overview-status');

    if (syncBtn) {
        syncBtn.addEventListener('click', function () {
            syncBtn.disabled = true;
            overviewStatus.textContent = '同步中...';
            post('sync_posts').then(function (res) {
                overviewStatus.textContent = '同步完成：新增 ' + (res.inserted || 0) + '，更新 ' + (res.updated || 0);
                loadStats();
            }).catch(function (e) {
                overviewStatus.textContent = '同步失败';
                console.error(e);
            }).finally(function () { syncBtn.disabled = false; });
        });
    }

    if (validateBtn) {
        validateBtn.addEventListener('click', function () {
            validateBtn.disabled = true;
            overviewStatus.textContent = '校验中...';
            get('validate_config').then(function (res) {
                overviewStatus.textContent = res.ok ? '配置有效' : '配置无效：' + (res.error || '');
            }).catch(function (e) {
                overviewStatus.textContent = '校验失败';
                console.error(e);
            }).finally(function () { validateBtn.disabled = false; });
        });
    }

    if (cfg.initialStats) renderStats(cfg.initialStats);
    loadStats();

    // Tag Enhance
    const startTagsBtn = document.getElementById('llm-seo-start-tags');
    const pauseTagsBtn = document.getElementById('llm-seo-pause-tags');
    const resetTagsBtn = document.getElementById('llm-seo-reset-tags');
    const tagsLog = document.getElementById('llm-seo-tags-log');
    const tagsProgress = document.getElementById('llm-seo-tags-progress');
    const tagsQuality = document.getElementById('llm-seo-tags-quality');
    const tagsFailures = document.getElementById('llm-seo-tags-failures');
    let tagRunning = false;

    function appendLog(line) {
        if (!tagsLog) return;
        const p = document.createElement('p');
        p.textContent = line;
        tagsLog.appendChild(p);
        tagsLog.scrollTop = tagsLog.scrollHeight;
    }

    function updateTagsProgress(stats) {
        const total = stats && stats.total_posts ? stats.total_posts : 1;
        const done = stats && stats.tag_done ? stats.tag_done : 0;
        const pct = total ? Math.min(100, Math.round(done / total * 100)) : 0;
        tagsProgress.style.width = pct + '%';
        tagsProgress.textContent = pct + '%';
    }

    function renderTagSummary(res) {
        if (res.stats) {
            let html = '<ul>';
            html += '<li>high: ' + (res.stats.tag_done || 0) + '</li>';
            html += '<li>failed: ' + (res.stats.tag_failed || 0) + '</li>';
            html += '<li>skipped: ' + (res.stats.tag_skipped || 0) + '</li>';
            html += '</ul>';
            tagsQuality.innerHTML = html;
        }
        if (res.failures && res.failures.length) {
            tagsFailures.innerHTML = '';
            res.failures.forEach(function (f) {
                const li = document.createElement('li');
                li.textContent = 'CID ' + f.cid + ': ' + (f.error || '');
                tagsFailures.appendChild(li);
            });
        }
    }

    function runTagBatch() {
        if (!tagRunning) return;
        post('enhance_tags').then(function (res) {
            if (res.ok) {
                if (res.log_lines) res.log_lines.forEach(appendLog);
                if (res.stats) {
                    renderStats(res.stats);
                    updateTagsProgress(res.stats);
                }
                renderTagSummary(res);
                if (!res.finished && tagRunning) {
                    setTimeout(runTagBatch, config.batch_interval_ms || 800);
                } else {
                    tagRunning = false;
                    startTagsBtn.disabled = false;
                    pauseTagsBtn.disabled = true;
                    pauseTagsBtn.textContent = '暂停';
                    appendLog('标签增强完成');
                }
            } else {
                tagRunning = false;
                startTagsBtn.disabled = false;
                pauseTagsBtn.disabled = true;
                appendLog('错误：' + (res.error || 'Unknown'));
            }
        }).catch(function (e) {
            tagRunning = false;
            startTagsBtn.disabled = false;
            pauseTagsBtn.disabled = true;
            appendLog('请求失败');
            console.error(e);
        });
    }

    if (startTagsBtn) {
        startTagsBtn.addEventListener('click', function () {
            tagRunning = true;
            startTagsBtn.disabled = true;
            pauseTagsBtn.disabled = false;
            pauseTagsBtn.textContent = '暂停';
            runTagBatch();
        });
    }

    if (pauseTagsBtn) {
        pauseTagsBtn.addEventListener('click', function () {
            if (tagRunning) {
                tagRunning = false;
                pauseTagsBtn.textContent = '继续';
            } else {
                tagRunning = true;
                pauseTagsBtn.textContent = '暂停';
                runTagBatch();
            }
        });
    }

    if (resetTagsBtn) {
        resetTagsBtn.addEventListener('click', function () {
            if (!confirm('确定重置标签增强状态？')) return;
            post('reset_tag_status').then(function () {
                tagsLog.innerHTML = '';
                tagsQuality.innerHTML = '';
                tagsFailures.innerHTML = '';
                tagsProgress.style.width = '0%';
                tagsProgress.textContent = '0%';
                loadStats();
            }).catch(function (e) { console.error(e); });
        });
    }

    // Meta Batch
    const metaFilter = document.getElementById('llm-seo-meta-filter');
    const metaSelectAllBtn = document.getElementById('llm-seo-meta-select-all');
    const metaCheckAll = document.getElementById('llm-seo-meta-check-all');
    const metaGenerateBtn = document.getElementById('llm-seo-meta-generate');
    const metaTableBody = document.querySelector('#llm-seo-meta-table tbody');
    const metaStatus = document.getElementById('llm-seo-meta-status');
    const metaProgress = document.getElementById('llm-seo-meta-progress');

    function renderMetaPosts(posts) {
        if (!metaTableBody) return;
        metaTableBody.innerHTML = '';
        if (!posts || !posts.length) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td colspan="5">没有文章</td>';
            metaTableBody.appendChild(tr);
            return;
        }
        posts.forEach(function (p) {
            const tr = document.createElement('tr');
            tr.dataset.cid = p.cid;
            tr.dataset.hasDesc = p.has_description ? 'true' : 'false';
            tr.innerHTML = '<td><input type="checkbox" class="llm-seo-meta-row-check" value="' + p.cid + '"></td>' +
                '<td>' + escapeHtml(p.title) + '</td>' +
                '<td>' + escapeHtml(p.date) + '</td>' +
                '<td class="llm-seo-preview">' + escapeHtml(p.description_preview) + '</td>' +
                '<td><button type="button" class="btn btn-xs llm-seo-meta-gen-btn" data-cid="' + p.cid + '">生成</button> <span class="llm-seo-status"></span></td>';
            metaTableBody.appendChild(tr);
        });
        bindMetaGenerateButtons();
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    function loadMetaPosts() {
        const filter = metaFilter ? metaFilter.value : 'all';
        get('get_meta_posts', { filter: filter }).then(function (res) {
            if (res.ok) renderMetaPosts(res.posts);
        }).catch(function (e) { console.error(e); });
    }

    if (metaFilter) metaFilter.addEventListener('change', loadMetaPosts);

    if (metaCheckAll) {
        metaCheckAll.addEventListener('change', function () {
            const checked = metaCheckAll.checked;
            document.querySelectorAll('.llm-seo-meta-row-check').forEach(function (cb) { cb.checked = checked; });
        });
    }

    if (metaSelectAllBtn) {
        metaSelectAllBtn.addEventListener('click', function () {
            document.querySelectorAll('.llm-seo-meta-row-check').forEach(function (cb) { cb.checked = true; });
        });
    }

    function bindMetaGenerateButtons() {
        document.querySelectorAll('.llm-seo-meta-gen-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const cid = parseInt(btn.dataset.cid, 10);
                generateMetaSingle(cid, btn);
            });
        });
    }

    function generateMetaSingle(cid, btn) {
        if (btn) { btn.disabled = true; btn.textContent = '生成中...'; }
        return post('generate_meta', { cid: cid, persist: 1 }).then(function (res) {
            const row = document.querySelector('tr[data-cid="' + cid + '"]');
            if (res.ok) {
                if (row) {
                    row.dataset.hasDesc = 'true';
                    row.querySelector('.llm-seo-preview').textContent = res.description ? res.description.substring(0, 50) : '';
                    row.querySelector('.llm-seo-status').textContent = '已生成';
                }
                if (btn) btn.textContent = '生成';
            } else {
                if (row) row.querySelector('.llm-seo-status').textContent = res.error || '失败';
                if (btn) btn.textContent = '重试';
            }
        }).catch(function (e) {
            console.error(e);
            if (btn) btn.textContent = '重试';
        }).finally(function () {
            if (btn) btn.disabled = false;
        });
    }

    function updateMetaProgress(finished, total) {
        const pct = total ? Math.min(100, Math.round(finished / total * 100)) : 0;
        metaProgress.style.width = pct + '%';
        metaProgress.textContent = pct + '%';
    }

    function runMetaBatch(cids) {
        const total = cids.length;
        if (!total) return;
        let finished = 0;
        let index = 0;
        const concurrency = Math.max(1, Math.min(5, config.meta_batch_concurrency || 3));
        const interval = config.batch_interval_ms || 800;
        metaStatus.textContent = '批量生成中...';

        function spawn() {
            if (index >= total) return;
            const cid = cids[index++];
            generateMetaSingle(cid, null).then(function () {
                finished++;
                updateMetaProgress(finished, total);
                spawn();
            }).catch(function () {
                finished++;
                updateMetaProgress(finished, total);
                spawn();
            });
        }

        for (let i = 0; i < Math.min(concurrency, total); i++) {
            setTimeout(spawn, i * interval);
        }
    }

    if (metaGenerateBtn) {
        metaGenerateBtn.addEventListener('click', function () {
            const checked = [];
            document.querySelectorAll('.llm-seo-meta-row-check:checked').forEach(function (cb) {
                checked.push(parseInt(cb.value, 10));
            });
            if (!checked.length) {
                metaStatus.textContent = '请先选择文章';
                return;
            }
            runMetaBatch(checked);
        });
    }

});
