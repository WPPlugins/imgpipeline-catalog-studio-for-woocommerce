(function () {
  'use strict';

  var cfg = window.ipcsAdminData || {};
  var i18n = cfg.i18n || {};

  var state = {
    filter: 'all',
    search: '',
    page: 1,
    connection: cfg.connection || { connected: false, balance: { total_credits: 0 } },
    summary: cfg.initialAudit ? cfg.initialAudit.summary : null,
    flaggedIds: cfg.initialAudit ? (cfg.initialAudit.flagged_ids || []) : [],
    pageData: cfg.initialAudit ? cfg.initialAudit.pageData : null,
    pollTimer: null,
    backdropDownTarget: null
  };

  function t(key, fallback) {
    return i18n[key] || fallback;
  }

  function postAjax(action, params) {
    var body = new URLSearchParams();
    body.set('action', action);
    body.set('nonce', cfg.nonce || '');
    Object.keys(params || {}).forEach(function (key) {
      body.set(key, String(params[key]));
    });

    return fetch(cfg.ajaxUrl || window.ajaxurl || '/wp-admin/admin-ajax.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (res) {
      return res.json();
    });
  }

  function showToast(message, type) {
    var toast = document.getElementById('ipcs-toast');
    var textEl = document.getElementById('ipcs-toast-text');
    if (!toast || !textEl) {
      return;
    }
    toast.className = 'ipcs-toast is-visible is-' + (type || 'info');
    textEl.textContent = message;
  }

  function hideToast() {
    var toast = document.getElementById('ipcs-toast');
    if (toast) {
      toast.className = 'ipcs-toast';
    }
  }

  function formatIssueLabel(code) {
    var map = {
      non_square: t('issueNonSquare', 'Non-Square'),
      low_res: t('issueLowRes', 'Low-Res'),
      raw_filename: t('issueRawFile', 'Raw Filename'),
      missing_alt: t('issueMissingAlt', 'Missing Alt'),
      missing_image: t('issueMissingImg', 'No Image')
    };
    return map[code] || code;
  }

  function updateConnectionUI(conn) {
    if (!conn) {
      return;
    }
    state.connection = conn;

    var dot = document.getElementById('ipcs-credit-dot');
    var creditText = document.getElementById('ipcs-credit-text');
    var connectCard = document.getElementById('ipcs-connect-card');
    var bulkBtn = document.getElementById('ipcs-bulk-fix-btn');
    var totalCredits = conn.balance ? Number(conn.balance.total_credits || 0) : 0;

    if (dot) {
      dot.className = 'ipcs-credit-dot' + (conn.connected ? (totalCredits > 0 ? ' is-connected' : ' is-low') : '');
    }
    if (creditText) {
      creditText.textContent = conn.connected
        ? (totalCredits + ' ' + t('creditsLabel', 'credits'))
        : t('notConnected', 'Not Connected');
    }
    if (connectCard) {
      connectCard.style.display = conn.connected ? 'none' : 'flex';
    }
    if (bulkBtn && state.summary) {
      bulkBtn.disabled = !conn.connected || Number(state.summary.fixable_flagged || 0) === 0;
    }

    renderConnectionSidebar(conn);
  }

  function renderConnectionSidebar(conn) {
    var box = document.getElementById('ipcs-connection-details');
    if (!box) {
      return;
    }
    box.innerHTML = '';

    if (!conn || !conn.connected) {
      var p = document.createElement('p');
      p.style.margin = '0';
      p.textContent = t('notConnectedDesc', 'This store is not connected yet. Local catalog auditing works offline with zero external calls.');
      box.appendChild(p);
      return;
    }

    function addLine(label, value) {
      var row = document.createElement('div');
      var strong = document.createElement('strong');
      strong.textContent = label + ' ';
      row.appendChild(strong);
      row.appendChild(document.createTextNode(String(value)));
      box.appendChild(row);
    }

    var planTitle = String(conn.plan || 'free').replace(/_/g, ' ').replace(/\b\w/g, function (ch) {
      return ch.toUpperCase();
    });
    var bal = conn.balance || {};
    addLine(t('domainLabel', 'Domain:'), conn.canonical_domain || '');
    addLine(t('planLabel', 'Plan:'), planTitle);
    addLine(t('processedLabel', 'Processed:'), Number(conn.processed_count || 0));
    addLine(
      t('creditsBreakdown', 'Free / Monthly / Pack:'),
      Number(bal.free_credits || 0) + ' / ' + Number(bal.monthly_credits || 0) + ' / ' + Number(bal.impulse_credits || 0)
    );

    var btnRow = document.createElement('div');
    btnRow.style.display = 'flex';
    btnRow.style.gap = '8px';
    btnRow.style.marginTop = '8px';

    var refreshBtn = document.createElement('button');
    refreshBtn.type = 'button';
    refreshBtn.id = 'ipcs-refresh-status-btn';
    refreshBtn.className = 'ipcs-btn ipcs-btn-secondary ipcs-btn-sm';
    refreshBtn.textContent = t('refreshBalance', 'Refresh Balance');
    refreshBtn.addEventListener('click', function () {
      refreshBtn.disabled = true;
      postAjax('ipcs_refresh_status', {}).then(function (res) {
        if (res && res.success && res.data && res.data.connection) {
          updateConnectionUI(res.data.connection);
          showToast(t('balanceSynced', 'Balance synced with ImgPipeline Studio.'), 'success');
        } else {
          showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
        }
      }).finally(function () {
        refreshBtn.disabled = false;
      });
    });

    var disconnectBtn = document.createElement('button');
    disconnectBtn.type = 'button';
    disconnectBtn.id = 'ipcs-disconnect-btn';
    disconnectBtn.className = 'ipcs-btn ipcs-btn-danger-soft ipcs-btn-sm';
    disconnectBtn.textContent = t('disconnectLabel', 'Disconnect');
    disconnectBtn.addEventListener('click', function () {
      disconnectBtn.disabled = true;
      postAjax('ipcs_disconnect_site', {}).then(function (res) {
        if (res && res.success && res.data) {
          updateConnectionUI(res.data.connection);
          showToast(t('disconnectedMsg', 'Disconnected from ImgPipeline Studio.'), 'info');
        }
      }).finally(function () {
        disconnectBtn.disabled = false;
      });
    });

    btnRow.appendChild(refreshBtn);
    btnRow.appendChild(disconnectBtn);
    box.appendChild(btnRow);
  }

  function updateSummaryUI(summary) {
    if (!summary) {
      return;
    }
    state.summary = summary;

    var scoreEl = document.getElementById('ipcs-kpi-score');
    if (scoreEl) {
      scoreEl.textContent = Number(summary.scanned_count || 0) > 0
        ? (String(summary.health_score) + '/100')
        : '--';
      scoreEl.classList.toggle('is-good', Number(summary.health_score || 0) >= 80);
    }

    var map = {
      'ipcs-kpi-flagged': summary.flagged_count,
      'ipcs-kpi-nonsquare': summary.non_square_count,
      'ipcs-kpi-lowres': summary.low_res_count,
      'ipcs-kpi-alt': summary.missing_alt,
      'ipcs-kpi-optimized': summary.optimized_count
    };
    Object.keys(map).forEach(function (id) {
      var el = document.getElementById(id);
      if (el) {
        el.textContent = String(Number(map[id] || 0));
      }
    });

    var rawBtn = document.getElementById('ipcs-filter-raw-btn');
    if (rawBtn) {
      rawBtn.textContent = t('rawFilenamesFmt', 'Raw Filenames (%d)').replace('%d', String(Number(summary.raw_file_count || 0)));
    }

    var bulkLabel = document.getElementById('ipcs-bulk-fix-label');
    var bulkBtn = document.getElementById('ipcs-bulk-fix-btn');
    if (bulkLabel) {
      bulkLabel.textContent = t('fixAllFlaggedFmt', 'Fix All Flagged (%d)').replace('%d', String(Number(summary.fixable_flagged || 0)));
    }
    if (bulkBtn) {
      bulkBtn.disabled = !state.connection.connected || Number(summary.fixable_flagged || 0) === 0;
    }
  }

  function createSvgPlaceholder() {
    var span = document.createElement('span');
    span.className = 'ipcs-thumb-placeholder';
    span.setAttribute('aria-hidden', 'true');
    span.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';
    return span;
  }

  function renderAuditTable(pageData) {
    var tbody = document.getElementById('ipcs-audit-tbody');
    var infoEl = document.getElementById('ipcs-pagination-info');
    var prevBtn = document.getElementById('ipcs-prev-page');
    var nextBtn = document.getElementById('ipcs-next-page');
    if (!tbody || !pageData) {
      return;
    }

    state.pageData = pageData;
    tbody.innerHTML = '';

    var items = pageData.items || [];
    if (!items.length) {
      var emptyRow = document.createElement('tr');
      var emptyCell = document.createElement('td');
      emptyCell.colSpan = 4;
      var emptyWrap = document.createElement('div');
      emptyWrap.className = 'ipcs-empty';
      var isEmptyCatalog = Boolean(state.summary && Number(state.summary.scanned_count || 0) === 0);
      var emptyHeading = document.createElement('h3');
      emptyHeading.textContent = isEmptyCatalog
        ? t('noProductsYet', 'No WooCommerce products found yet.')
        : t('noFlaggedProducts', 'No flagged products match this view.');
      emptyWrap.appendChild(emptyHeading);
      if (isEmptyCatalog) {
        var emptyDesc = document.createElement('p');
        emptyDesc.textContent = t('noProductsDesc', 'Add a WooCommerce product with a featured image, then click Rescan Catalog to run your 100% local Catalog Health Audit.');
        emptyWrap.appendChild(emptyDesc);
        if (cfg.newProductUrl) {
          var addLink = document.createElement('a');
          addLink.className = 'ipcs-btn ipcs-btn-primary ipcs-btn-sm';
          addLink.href = cfg.newProductUrl;
          addLink.textContent = t('addFirstProduct', 'Add Your First Product');
          emptyWrap.appendChild(addLink);
        }
      }
      emptyCell.appendChild(emptyWrap);
      emptyRow.appendChild(emptyCell);
      tbody.appendChild(emptyRow);
    } else {
      items.forEach(function (row) {
        tbody.appendChild(buildProductRow(row));
      });
    }

    if (infoEl) {
      var tmpl = t('paginationText', 'Page %1$d of %2$d (%3$d products)');
      infoEl.textContent = tmpl
        .replace('%1$d', String(pageData.page || 1))
        .replace('%2$d', String(pageData.total_pages || 1))
        .replace('%3$d', String(pageData.total_filtered || 0));
    }
    if (prevBtn) {
      prevBtn.disabled = Number(pageData.page || 1) <= 1;
    }
    if (nextBtn) {
      nextBtn.disabled = Number(pageData.page || 1) >= Number(pageData.total_pages || 1);
    }
  }

  function buildProductRow(row) {
    var tr = document.createElement('tr');
    tr.setAttribute('data-product-id', String(row.product_id));

    // Column 1: Product Thumbnail + Name + Filename
    var tdProd = document.createElement('td');
    var prodWrap = document.createElement('div');
    prodWrap.className = 'ipcs-product-cell';

    if (row.thumb_url) {
      var img = document.createElement('img');
      img.className = 'ipcs-thumb';
      img.src = row.thumb_url;
      img.alt = row.alt_text || row.title || '';
      img.loading = 'lazy';
      prodWrap.appendChild(img);
    } else {
      prodWrap.appendChild(createSvgPlaceholder());
    }

    var textBox = document.createElement('div');
    var link = document.createElement('a');
    link.className = 'ipcs-product-title';
    link.href = row.edit_url || '#';
    link.textContent = row.title || ('#' + row.product_id);
    textBox.appendChild(link);

    var meta = document.createElement('div');
    meta.className = 'ipcs-product-meta';
    var parts = [];
    if (row.sku) {
      parts.push('SKU: ' + row.sku);
    }
    if (row.filename) {
      parts.push(row.filename);
    }
    meta.textContent = parts.join(' \u2022 ');
    textBox.appendChild(meta);

    prodWrap.appendChild(textBox);
    tdProd.appendChild(prodWrap);
    tr.appendChild(tdProd);

    // Column 2: Dimensions
    var tdDim = document.createElement('td');
    tdDim.className = 'ipcs-product-meta';
    tdDim.textContent = (row.width > 0 && row.height > 0)
      ? (row.width + 'x' + row.height + ' px')
      : '--';
    tr.appendChild(tdDim);

    // Column 3: Issue Chips
    var tdIssues = document.createElement('td');
    var chips = document.createElement('div');
    chips.className = 'ipcs-chips';

    if (row.is_optimized) {
      var optChip = document.createElement('span');
      optChip.className = 'ipcs-chip ipcs-chip-brand';
      optChip.textContent = t('statusOptimized', 'Studio 1:1');
      chips.appendChild(optChip);
    }

    if (!row.issues || !row.issues.length) {
      var okChip = document.createElement('span');
      okChip.className = 'ipcs-chip ipcs-chip-ok';
      okChip.textContent = t('statusHealthy', 'Catalog Ready');
      chips.appendChild(okChip);
    } else {
      row.issues.forEach(function (issueCode) {
        var chip = document.createElement('span');
        chip.className = 'ipcs-chip ipcs-chip-warn';
        chip.textContent = formatIssueLabel(issueCode);
        chips.appendChild(chip);
      });
    }

    tdIssues.appendChild(chips);
    tr.appendChild(tdIssues);

    // Column 4: Actions
    var tdAct = document.createElement('td');
    var actWrap = document.createElement('div');
    actWrap.className = 'ipcs-row-actions';

    if (row.is_optimized && row.original_thumb_url && row.thumb_url) {
      var cmpBtn = document.createElement('button');
      cmpBtn.type = 'button';
      cmpBtn.className = 'ipcs-btn ipcs-btn-ghost ipcs-btn-sm';
      cmpBtn.textContent = t('preview', 'Compare');
      cmpBtn.addEventListener('click', function () {
        openCompareModal(row.title, row.original_thumb_url, row.thumb_url, {
          filename: row.filename,
          alt_text: row.alt_text
        });
      });
      actWrap.appendChild(cmpBtn);
    }

    if (row.can_undo) {
      var undoBtn = document.createElement('button');
      undoBtn.type = 'button';
      undoBtn.className = 'ipcs-btn ipcs-btn-secondary ipcs-btn-sm';
      undoBtn.textContent = t('undo', 'Undo');
      undoBtn.addEventListener('click', function () {
        handleUndoProduct(row.product_id, undoBtn);
      });
      actWrap.appendChild(undoBtn);
    }

    if (row.can_fix) {
      var fixBtn = document.createElement('button');
      fixBtn.type = 'button';
      fixBtn.className = 'ipcs-btn ' + (row.is_optimized ? 'ipcs-btn-secondary' : 'ipcs-btn-primary') + ' ipcs-btn-sm';
      fixBtn.textContent = row.is_optimized ? t('reFixPhoto', 'Re-Fix') : t('fixPhoto', 'Fix Photo');
      fixBtn.addEventListener('click', function () {
        handleFixProduct(row.product_id, fixBtn);
      });
      actWrap.appendChild(fixBtn);
    }

    tdAct.appendChild(actWrap);
    tr.appendChild(tdAct);

    return tr;
  }

  function loadAudit(forceRefresh) {
    var rescanBtn = document.getElementById('ipcs-rescan-btn');
    if (forceRefresh && rescanBtn) {
      rescanBtn.disabled = true;
    }

    return postAjax('ipcs_run_audit', {
      force: forceRefresh ? '1' : '0',
      filter: state.filter,
      search: state.search,
      page: state.page
    }).then(function (res) {
      if (res && res.success && res.data) {
        state.flaggedIds = res.data.flagged_ids || [];
        updateSummaryUI(res.data.summary);
        renderAuditTable(res.data.pageData);
        if (forceRefresh) {
          showToast(t('scanComplete', 'Local catalog audit updated.'), 'success');
        }
      } else {
        showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
      }
    }).catch(function () {
      showToast(t('networkError', 'Request failed.'), 'error');
    }).finally(function () {
      if (rescanBtn) {
        rescanBtn.disabled = false;
      }
    });
  }

  function handleFixProduct(productId, btn) {
    if (!state.connection.connected) {
      showToast(t('connectFirst', 'Connect ImgPipeline Studio above to unlock 20 free lifetime cutouts.'), 'info');
      var connectBtn = document.getElementById('ipcs-connect-free-btn');
      if (connectBtn) {
        connectBtn.focus();
      }
      return;
    }

    var origLabel = btn.textContent;
    btn.disabled = true;
    btn.textContent = t('fixing', 'Fixing...');

    postAjax('ipcs_fix_product', { product_id: productId }).then(function (res) {
      if (res && res.success && res.data) {
        updateConnectionUI(res.data.connection);
        showToast(t('fixedSuccess', 'Product photo normalized to 1:1 studio frame.'), 'success');
        if (res.data.before_url && res.data.after_url) {
          openCompareModal(
            (res.data.product_row && res.data.product_row.title) || ('#' + productId),
            res.data.before_url,
            res.data.after_url,
            res.data.seo || {}
          );
        }
        loadAudit(false);
      } else {
        if (res && res.data && res.data.connection) {
          updateConnectionUI(res.data.connection);
        }
        showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
      }
    }).catch(function () {
      showToast(t('networkError', 'Request failed.'), 'error');
    }).finally(function () {
      btn.disabled = false;
      btn.textContent = origLabel;
    });
  }

  function handleUndoProduct(productId, btn) {
    var origLabel = btn.textContent;
    btn.disabled = true;
    btn.textContent = t('undoing', 'Restoring...');

    postAjax('ipcs_undo_product', { product_id: productId }).then(function (res) {
      if (res && res.success) {
        var restoredCloud = Boolean(res.data && res.data.restored_from === 'cloud_backup');
        var undoMsg = restoredCloud
          ? t('undoSuccessCloud', 'Local original was deleted; archived original restored from your ImgPipeline cloud backup.')
          : t('undoSuccess', 'Original product photo restored locally from your Media Library.');
        showToast(undoMsg, 'success');
        loadAudit(false);
      } else {
        showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
      }
    }).catch(function () {
      showToast(t('networkError', 'Request failed.'), 'error');
    }).finally(function () {
      btn.disabled = false;
      btn.textContent = origLabel;
    });
  }

  function updateProgressUI(completed, total, label) {
    var card = document.getElementById('ipcs-progress-card');
    var lbl = document.getElementById('ipcs-progress-label');
    var pctEl = document.getElementById('ipcs-progress-pct');
    var fill = document.getElementById('ipcs-progress-fill');
    if (!card || !lbl || !pctEl || !fill) {
      return;
    }
    var pct = total > 0 ? Math.min(100, Math.round((completed / total) * 100)) : 0;
    card.classList.add('is-visible');
    lbl.textContent = label || t('bulkProgress', 'Optimizing catalog: %1$d of %2$d completed')
      .replace('%1$d', String(completed))
      .replace('%2$d', String(total));
    pctEl.textContent = pct + '%';
    fill.style.width = pct + '%';
  }

  function runClientBatchFallback(productIds) {
    var total = productIds.length;
    var index = 0;
    var completed = 0;
    var failed = 0;

    function nextItem() {
      if (index >= total) {
        updateProgressUI(completed, total);
        var doneMsg = t('bulkDone', 'Bulk optimization finished (%1$d completed, %2$d skipped).')
          .replace('%1$d', String(completed))
          .replace('%2$d', String(failed));
        showToast(doneMsg, 'success');
        loadAudit(true);
        return;
      }

      var pid = productIds[index];
      index += 1;
      updateProgressUI(completed, total);

      postAjax('ipcs_fix_product', { product_id: pid }).then(function (res) {
        if (res && res.success && res.data) {
          completed += 1;
          updateConnectionUI(res.data.connection);
          nextItem();
        } else {
          failed += 1;
          if (res && res.data && res.data.code === 'ipcs_insufficient_credits') {
            showToast(res.data.message || t('networkError', 'Insufficient credits.'), 'error');
            loadAudit(true);
            return;
          }
          nextItem();
        }
      }).catch(function () {
        failed += 1;
        nextItem();
      });
    }

    nextItem();
  }

  function pollActionSchedulerStatus() {
    if (state.pollTimer) {
      window.clearTimeout(state.pollTimer);
      state.pollTimer = null;
    }

    var bulkBtn = document.getElementById('ipcs-bulk-fix-btn');

    postAjax('ipcs_bulk_status', {}).then(function (res) {
      if (!res || !res.success || !res.data) {
        if (bulkBtn) {
          bulkBtn.disabled = false;
        }
        showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
        return;
      }
      updateConnectionUI(res.data.connection);
      var st = res.data.state || {};
      var pending = Number(res.data.pending || 0);
      var total = Number(st.total || 0);
      var completed = Number(st.completed || 0);
      var failed = Number(st.failed || 0);

      if (total > 0) {
        updateProgressUI(completed + failed, total);
      }

      if (pending > 0 && !st.stopped_credits) {
        state.pollTimer = window.setTimeout(pollActionSchedulerStatus, 3500);
      } else {
        if (bulkBtn) {
          bulkBtn.disabled = false;
        }
        if (total > 0) {
          var doneMsg = st.stopped_credits && st.last_error
            ? st.last_error
            : t('bulkDone', 'Bulk optimization finished (%1$d completed, %2$d skipped).')
              .replace('%1$d', String(completed))
              .replace('%2$d', String(failed));
          showToast(doneMsg, st.stopped_credits ? 'error' : 'success');
          loadAudit(true);
        }
      }
    }).catch(function () {
      if (bulkBtn) {
        bulkBtn.disabled = false;
      }
      showToast(t('networkError', 'Request failed. Please check your connection and try again.'), 'error');
    });
  }

  function openCompareModal(title, beforeUrl, afterUrl, seo) {
    var modal = document.getElementById('ipcs-compare-modal');
    var titleEl = document.getElementById('ipcs-compare-title');
    var beforeWrap = document.getElementById('ipcs-compare-before-wrap');
    var afterWrap = document.getElementById('ipcs-compare-after-wrap');
    var seoEl = document.getElementById('ipcs-compare-seo');
    if (!modal || !beforeWrap || !afterWrap) {
      return;
    }

    if (titleEl) {
      titleEl.textContent = title || 'Before & After Studio Preview';
    }

    beforeWrap.innerHTML = '';
    if (beforeUrl) {
      var beforeImg = document.createElement('img');
      beforeImg.src = beforeUrl;
      beforeImg.alt = t('originalPhotoAlt', 'Original product photo');
      beforeWrap.appendChild(beforeImg);
    }

    afterWrap.innerHTML = '';
    if (afterUrl) {
      var afterImg = document.createElement('img');
      afterImg.src = afterUrl;
      afterImg.alt = t('studioPhotoAlt', 'Studio product photo');
      afterWrap.appendChild(afterImg);
    }

    if (seoEl) {
      seoEl.innerHTML = '';
      if (seo && seo.filename) {
        var fRow = document.createElement('div');
        var fStrong = document.createElement('strong');
        fStrong.textContent = t('seoFilenameLabel', 'SEO Filename: ');
        fRow.appendChild(fStrong);
        fRow.appendChild(document.createTextNode(seo.filename));
        seoEl.appendChild(fRow);
      }
      if (seo && seo.alt_text) {
        var aRow = document.createElement('div');
        var aStrong = document.createElement('strong');
        aStrong.textContent = t('seoAltLabel', 'SEO Alt Text: ');
        aRow.appendChild(aStrong);
        aRow.appendChild(document.createTextNode(seo.alt_text));
        seoEl.appendChild(aRow);
      }
      seoEl.style.display = seoEl.children.length ? 'grid' : 'none';
    }

    modal.classList.add('is-open');
  }

  function closeCompareModal() {
    var modal = document.getElementById('ipcs-compare-modal');
    if (modal) {
      modal.classList.remove('is-open');
    }
  }

  function initMetabox() {
    var fixBtn = document.getElementById('ipcs-metabox-fix-btn');
    var undoBtn = document.getElementById('ipcs-metabox-undo-btn');
    var statusEl = document.getElementById('ipcs-metabox-status');
    var previewEl = document.getElementById('ipcs-metabox-preview');
    var chipsEl = document.getElementById('ipcs-metabox-chips');
    if (!fixBtn && !undoBtn) {
      return;
    }

    function setMetaboxStatus(msg, isError) {
      if (!statusEl) {
        return;
      }
      statusEl.className = 'ipcs-metabox-status ' + (isError ? 'is-err' : 'is-ok');
      statusEl.textContent = msg;
    }

    function updateMetaboxPreview(beforeUrl, afterUrl) {
      if (!previewEl) {
        return;
      }
      previewEl.innerHTML = '';
      if (beforeUrl && afterUrl) {
        var fig1 = document.createElement('figure');
        var img1 = document.createElement('img');
        img1.src = beforeUrl;
        img1.alt = t('beforeLabel', 'Before');
        var cap1 = document.createElement('figcaption');
        cap1.textContent = t('beforeLabel', 'Before');
        fig1.appendChild(img1);
        fig1.appendChild(cap1);

        var fig2 = document.createElement('figure');
        var img2 = document.createElement('img');
        img2.src = afterUrl;
        img2.alt = t('statusOptimized', 'Studio 1:1');
        var cap2 = document.createElement('figcaption');
        cap2.textContent = t('statusOptimized', 'Studio 1:1');
        fig2.appendChild(img2);
        fig2.appendChild(cap2);

        previewEl.appendChild(fig1);
        previewEl.appendChild(fig2);
      } else if (afterUrl) {
        var fig = document.createElement('figure');
        fig.style.gridColumn = '1 / -1';
        var img = document.createElement('img');
        img.src = afterUrl;
        img.alt = t('productImageLabel', 'Product image');
        fig.appendChild(img);
        previewEl.appendChild(fig);
      }
    }

    if (fixBtn) {
      fixBtn.addEventListener('click', function () {
        var pid = Number(fixBtn.getAttribute('data-product-id') || 0);
        if (!pid) {
          return;
        }
        var orig = fixBtn.textContent;
        fixBtn.disabled = true;
        fixBtn.textContent = t('fixing', 'Fixing...');
        setMetaboxStatus('', false);

        postAjax('ipcs_fix_product', { product_id: pid }).then(function (res) {
          if (res && res.success && res.data) {
            setMetaboxStatus(t('fixedSuccess', 'Product photo normalized to 1:1 studio frame.'), false);
            updateMetaboxPreview(res.data.before_url, res.data.after_url);
            if (undoBtn) {
              undoBtn.style.display = 'inline-flex';
            }
            if (chipsEl) {
              chipsEl.innerHTML = '';
              var okChip = document.createElement('span');
              okChip.className = 'ipcs-chip ipcs-chip-ok';
              okChip.textContent = t('statusHealthy', 'Catalog Ready');
              var stChip = document.createElement('span');
              stChip.className = 'ipcs-chip ipcs-chip-brand';
              stChip.textContent = t('statusOptimized', 'Studio 1:1');
              chipsEl.appendChild(okChip);
              chipsEl.appendChild(stChip);
            }
            fixBtn.textContent = t('reFixPhoto', 'Re-Fix');
          } else {
            setMetaboxStatus((res && res.data && res.data.message) || t('networkError', 'Request failed.'), true);
            fixBtn.textContent = orig;
          }
        }).catch(function () {
          setMetaboxStatus(t('networkError', 'Request failed.'), true);
          fixBtn.textContent = orig;
        }).finally(function () {
          fixBtn.disabled = false;
        });
      });
    }

    if (undoBtn) {
      undoBtn.addEventListener('click', function () {
        var pid = Number(undoBtn.getAttribute('data-product-id') || 0);
        if (!pid) {
          return;
        }
        var orig = undoBtn.textContent;
        undoBtn.disabled = true;
        undoBtn.textContent = t('undoing', 'Restoring...');

        postAjax('ipcs_undo_product', { product_id: pid }).then(function (res) {
          if (res && res.success && res.data) {
            var restoredCloud = Boolean(res.data.restored_from === 'cloud_backup');
            var undoMsg = restoredCloud
              ? t('undoSuccessCloud', 'Local original was deleted; archived original restored from your ImgPipeline cloud backup.')
              : t('undoSuccess', 'Original product photo restored locally from your Media Library.');
            setMetaboxStatus(undoMsg, false);
            undoBtn.style.display = 'none';
            if (fixBtn) {
              fixBtn.textContent = t('fixPhoto', 'Fix Photo');
            }
            if (res.data.product_row && res.data.product_row.thumb_url) {
              updateMetaboxPreview('', res.data.product_row.thumb_url);
            }
            if (chipsEl && res.data.product_row) {
              chipsEl.innerHTML = '';
              var issues = Array.isArray(res.data.product_row.issues) ? res.data.product_row.issues : [];
              if (!issues.length) {
                var readyChip = document.createElement('span');
                readyChip.className = 'ipcs-chip ipcs-chip-ok';
                readyChip.textContent = t('statusHealthy', 'Catalog Ready');
                chipsEl.appendChild(readyChip);
              } else {
                issues.forEach(function (issueCode) {
                  var issueChip = document.createElement('span');
                  issueChip.className = 'ipcs-chip ipcs-chip-warn';
                  issueChip.textContent = formatIssueLabel(issueCode);
                  chipsEl.appendChild(issueChip);
                });
              }
            }
          } else {
            setMetaboxStatus((res && res.data && res.data.message) || t('networkError', 'Request failed.'), true);
          }
        }).catch(function () {
          setMetaboxStatus(t('networkError', 'Request failed.'), true);
        }).finally(function () {
          undoBtn.disabled = false;
          undoBtn.textContent = orig;
        });
      });
    }
  }

  function initStudioPage() {
    var root = document.getElementById('ipcs-studio-app');
    if (!root) {
      return;
    }

    if (state.pageData) {
      renderAuditTable(state.pageData);
    }

    // Tabs
    var tabButtons = root.querySelectorAll('.ipcs-tab-btn');
    function activateTab(target) {
      tabButtons.forEach(function (b) {
        var active = b.getAttribute('data-tab') === target;
        b.classList.toggle('is-active', active);
        b.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      root.querySelectorAll('.ipcs-tab-panel').forEach(function (panel) {
        panel.classList.toggle('is-active', panel.id === 'ipcs-panel-' + target);
      });
    }
    tabButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        activateTab(btn.getAttribute('data-tab'));
      });
    });

    // Preserve Settings tab and show confirmation banner after options.php redirect or checkout return
    if (typeof window.URLSearchParams === 'function') {
      var query = new window.URLSearchParams(window.location.search);
      if (query.get('settings-updated') === 'true') {
        activateTab('settings');
        showToast(t('settingsSaved', 'Studio settings saved.'), 'success');
      } else if (query.get('ipcs_checkout') === 'returned') {
        showToast(t('checkoutSynced', 'Credit balance synced after checkout.'), 'success');
      }
    }

    // Clickable KPI filter cards
    var kpiCards = root.querySelectorAll('.ipcs-kpi-card');
    kpiCards.forEach(function (card) {
      card.addEventListener('click', function () {
        state.filter = card.getAttribute('data-filter') || 'all';
        state.page = 1;
        kpiCards.forEach(function (c) {
          c.classList.toggle('is-active', c === card);
        });
        loadAudit(false);
      });
    });

    var rawBtn = document.getElementById('ipcs-filter-raw-btn');
    if (rawBtn) {
      rawBtn.addEventListener('click', function () {
        state.filter = state.filter === 'raw_filename' ? 'all' : 'raw_filename';
        state.page = 1;
        kpiCards.forEach(function (c) {
          c.classList.toggle('is-active', state.filter === 'all' && c.getAttribute('data-filter') === 'all');
        });
        loadAudit(false);
      });
    }

    // Search with X clear button
    var searchInput = document.getElementById('ipcs-search-input');
    var searchClear = document.getElementById('ipcs-search-clear');
    var searchDebounce = null;
    if (searchInput) {
      searchInput.addEventListener('input', function () {
        state.search = searchInput.value.trim();
        state.page = 1;
        if (searchClear) {
          searchClear.classList.toggle('is-visible', state.search.length > 0);
        }
        window.clearTimeout(searchDebounce);
        searchDebounce = window.setTimeout(function () {
          loadAudit(false);
        }, 250);
      });
    }
    if (searchClear && searchInput) {
      searchClear.addEventListener('click', function () {
        searchInput.value = '';
        state.search = '';
        state.page = 1;
        searchClear.classList.remove('is-visible');
        loadAudit(false);
        searchInput.focus();
      });
    }

    // Pagination
    var prevBtn = document.getElementById('ipcs-prev-page');
    var nextBtn = document.getElementById('ipcs-next-page');
    if (prevBtn) {
      prevBtn.addEventListener('click', function () {
        if (state.page > 1) {
          state.page -= 1;
          loadAudit(false);
        }
      });
    }
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        if (state.pageData && state.page < Number(state.pageData.total_pages || 1)) {
          state.page += 1;
          loadAudit(false);
        }
      });
    }

    // Rescan button
    var rescanBtn = document.getElementById('ipcs-rescan-btn');
    if (rescanBtn) {
      rescanBtn.addEventListener('click', function () {
        loadAudit(true);
      });
    }

    // Toast dismiss
    var toastClose = document.getElementById('ipcs-toast-close');
    if (toastClose) {
      toastClose.addEventListener('click', hideToast);
    }

    // Connect 1-click free studio
    var connectFreeBtn = document.getElementById('ipcs-connect-free-btn');
    if (connectFreeBtn) {
      connectFreeBtn.addEventListener('click', function () {
        var orig = connectFreeBtn.textContent;
        connectFreeBtn.disabled = true;
        connectFreeBtn.textContent = t('connecting', 'Connecting...');
        postAjax('ipcs_connect_site', {}).then(function (res) {
          if (res && res.success && res.data && res.data.connection) {
            updateConnectionUI(res.data.connection);
            showToast(t('connectedMsg', 'Connected to ImgPipeline Studio.'), 'success');
          } else {
            showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
          }
        }).catch(function () {
          showToast(t('networkError', 'Request failed.'), 'error');
        }).finally(function () {
          connectFreeBtn.disabled = false;
          connectFreeBtn.textContent = orig;
        });
      });
    }

    var toggleKeyBtn = document.getElementById('ipcs-toggle-key-btn');
    var keyForm = document.getElementById('ipcs-key-form');
    if (toggleKeyBtn && keyForm) {
      toggleKeyBtn.addEventListener('click', function () {
        keyForm.classList.toggle('is-open');
        var input = document.getElementById('ipcs-api-key-input');
        if (keyForm.classList.contains('is-open') && input) {
          input.focus();
        }
      });
    }

    var connectKeyBtn = document.getElementById('ipcs-connect-key-btn');
    if (connectKeyBtn) {
      connectKeyBtn.addEventListener('click', function () {
        var input = document.getElementById('ipcs-api-key-input');
        var key = input ? input.value.trim() : '';
        if (!key) {
          if (input) {
            input.focus();
          }
          return;
        }
        var orig = connectKeyBtn.textContent;
        connectKeyBtn.disabled = true;
        connectKeyBtn.textContent = t('connecting', 'Connecting...');
        postAjax('ipcs_connect_site', { api_key: key }).then(function (res) {
          if (res && res.success && res.data && res.data.connection) {
            updateConnectionUI(res.data.connection);
            showToast(t('connectedMsg', 'Connected to ImgPipeline Studio.'), 'success');
            if (input) {
              input.value = '';
            }
          } else {
            showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
          }
        }).catch(function () {
          showToast(t('networkError', 'Request failed.'), 'error');
        }).finally(function () {
          connectKeyBtn.disabled = false;
          connectKeyBtn.textContent = orig;
        });
      });
    }

    // Sync initial sidebar handlers & connection UI
    renderConnectionSidebar(state.connection);

    // Bulk Fix button
    var bulkBtn = document.getElementById('ipcs-bulk-fix-btn');
    if (bulkBtn) {
      bulkBtn.addEventListener('click', function () {
        bulkBtn.disabled = true;
        postAjax('ipcs_bulk_queue', {}).then(function (res) {
          if (res && res.success && res.data) {
            if (res.data.mode === 'ajax_batch' && Array.isArray(res.data.product_ids)) {
              runClientBatchFallback(res.data.product_ids);
            } else {
              updateProgressUI(0, Number(res.data.queued || 0));
              pollActionSchedulerStatus();
            }
          } else {
            showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
            bulkBtn.disabled = false;
          }
        }).catch(function () {
          showToast(t('networkError', 'Request failed.'), 'error');
          bulkBtn.disabled = false;
        });
      });
    }

    // Segmented radio visual sync (replaces native select)
    root.querySelectorAll('.ipcs-segmented').forEach(function (group) {
      var radios = group.querySelectorAll('input[type="radio"]');
      radios.forEach(function (radio) {
        radio.addEventListener('change', function () {
          group.querySelectorAll('.ipcs-seg-option').forEach(function (opt) {
            var input = opt.querySelector('input[type="radio"]');
            opt.classList.toggle('is-selected', Boolean(input && input.checked));
          });
        });
      });
    });

    // Background swatches sync
    var bgInput = document.getElementById('ipcs-bg-hex-input');
    var swatches = root.querySelectorAll('.ipcs-swatch-btn');
    swatches.forEach(function (sw) {
      sw.addEventListener('click', function () {
        var hex = sw.getAttribute('data-hex') || '#FFFFFF';
        if (bgInput) {
          bgInput.value = hex;
        }
        swatches.forEach(function (other) {
          other.classList.toggle('is-selected', other === sw);
        });
      });
    });
    if (bgInput) {
      bgInput.addEventListener('input', function () {
        var val = bgInput.value.trim().toUpperCase();
        swatches.forEach(function (sw) {
          sw.classList.toggle('is-selected', (sw.getAttribute('data-hex') || '').toUpperCase() === val);
        });
      });
    }

    // Checkout plan buttons
    root.querySelectorAll('.ipcs-checkout-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (!state.connection.connected) {
          showToast(t('connectFirst', 'Connect ImgPipeline Studio above first.'), 'info');
          return;
        }
        var tier = btn.getAttribute('data-tier') || '';
        var orig = btn.textContent;
        btn.disabled = true;
        btn.textContent = t('openingCheckout', 'Opening Stripe Checkout...');

        postAjax('ipcs_create_checkout', { tier: tier }).then(function (res) {
          if (res && res.success && res.data && res.data.checkout_url) {
            window.location.href = res.data.checkout_url;
          } else {
            showToast((res && res.data && res.data.message) || t('networkError', 'Request failed.'), 'error');
            btn.disabled = false;
            btn.textContent = orig;
          }
        }).catch(function () {
          showToast(t('networkError', 'Request failed.'), 'error');
          btn.disabled = false;
          btn.textContent = orig;
        });
      });
    });

    // Compare Modal close discipline (both mousedown & click on backdrop, plus Escape)
    var modal = document.getElementById('ipcs-compare-modal');
    var modalClose = document.getElementById('ipcs-compare-close');
    if (modalClose) {
      modalClose.addEventListener('click', closeCompareModal);
    }
    if (modal) {
      modal.addEventListener('mousedown', function (e) {
        state.backdropDownTarget = e.target;
      });
      modal.addEventListener('click', function (e) {
        if (e.target === modal && state.backdropDownTarget === modal) {
          closeCompareModal();
        }
        state.backdropDownTarget = null;
      });
    }
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeCompareModal();
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    initStudioPage();
    initMetabox();
  });
})();
