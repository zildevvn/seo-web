(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		const app = document.getElementById('seo-web-analytics-app');
		const blogPanel = document.getElementById('seo-web-primary-panel-blog');
		if (!app || !blogPanel) return;

		const config = window.seoWebAdmin || {};
		const webId = app.getAttribute('data-web-id') || '0';
		const userId = config.currentUserId || '0';
		const navStorageKey = `seo_web_nav_state_${userId}_${webId}`;

		const blogTabs = Array.from(document.querySelectorAll('.seo-web-blog-tabs [data-blog-tab]'));
		const blogPanels = Array.from(document.querySelectorAll('.seo-web-blog-panel'));
		const queueBadge = document.getElementById('seo-web-blog-queue-badge');
		const overviewWrap = document.getElementById('seo-web-blog-overview-content');
		const settingsForm = document.getElementById('seo-web-blog-settings-form');
		const settingsNotice = document.getElementById('seo-web-blog-settings-notice');
		const addForm = document.getElementById('seo-web-blog-add-form');
		const queueNotice = document.getElementById('seo-web-blog-queue-notice');
		const queueListWrap = document.getElementById('seo-web-blog-queue-list');
		const suggestionsWrap = document.getElementById('seo-web-blog-suggestions-list');
		const autoblogWrap = document.getElementById('seo-web-blog-autoblog-content');
		const autoblogLogsWrap = document.getElementById('seo-web-autoblog-logs-wrap');
		const runTestBtn = document.getElementById('seo-web-autoblog-run-test-btn');
		const runTestNotice = document.getElementById('seo-web-autoblog-test-notice');
		const publishModeSel = document.getElementById('seo_web_blog_publish_mode');
		const restOnlyRows = Array.from(document.querySelectorAll('.seo-web-blog-rest-only'));
		const remoteUserInput = document.getElementById('seo_web_blog_remote_user');
		const remotePassBadge = document.getElementById('seo-web-blog-remote-pass-badge');
		const remotePassInput = document.getElementById('seo_web_blog_remote_pass');
		const clearRemotePassCb = document.getElementById('seo_web_blog_clear_remote_pass');
		const aiStatusPill = document.getElementById('seo-web-blog-ai-status-pill');
		const aiProviderLabel = document.getElementById('seo-web-blog-ai-provider-label');
		const testConnBtn = document.getElementById('seo-web-blog-test-conn-btn');
		const connNotice = document.getElementById('seo-web-blog-conn-notice');
		const testDriveBtn = document.getElementById('seo-web-blog-test-drive-btn');
		const driveNotice = document.getElementById('seo-web-blog-drive-notice');
		const driveFolderInput = document.getElementById('seo_web_blog_drive_folder');
		const driveMaxInput = document.getElementById('seo_web_blog_drive_max');
		const driveReuseCb = document.getElementById('seo_web_blog_drive_reuse');
		const targetUrlEl = document.getElementById('seo-web-blog-target-url');
		const targetAdminEl = document.getElementById('seo-web-blog-target-admin');
		const targetErrEl = document.getElementById('seo-web-blog-target-err');
		const bqSearch = document.getElementById('seo-web-bq-search');
		const bqStatusFilter = document.getElementById('seo-web-bq-filter-status');
		const bqCatFilter = document.getElementById('seo-web-bq-filter-category');
		const bqTitleInput = document.getElementById('seo_web_bq_title');
		const bqKwInput = document.getElementById('seo_web_bq_kw');
		const bqSecInput = document.getElementById('seo_web_bq_sec');
		const bqClusterInput = document.getElementById('seo_web_bq_cluster');
		const bqMetaDescInput = document.getElementById('seo_web_bq_meta_desc');
		const bqSuggestTitleBtn = document.getElementById('seo-web-bq-suggest-title-btn');
		const bqTitleCounter = document.getElementById('seo-web-bq-title-counter');
		const bqTitleWarn = document.getElementById('seo-web-bq-title-warn');
		const bqDescCounter = document.getElementById('seo-web-bq-desc-counter');
		const bqDescWarn = document.getElementById('seo-web-bq-desc-warn');
		const bqMetaSugWrap = document.getElementById('seo-web-bq-meta-suggestions');
		const bqCatsBox = document.getElementById('seo-web-bq-cats-box');
		const bqCatsStatus = document.getElementById('seo-web-bq-cats-status');
		const bqCatSearch = document.getElementById('seo_web_bq_cat_search');
		const bqRefreshCatsBtn = document.getElementById('seo-web-bq-refresh-cats-btn');

		let blogData = { settings: {}, queue: [], suggestions: { has_seo_data: false, items: [] }, autoblog: [], autoblog_logs: [], categories: [], categories_error: '' };
		let blogLoaded = false;

		const escapeHtml = (str) => {
			const div = document.createElement('div');
			div.textContent = str === null || str === undefined ? '' : String(str);
			return div.innerHTML;
		};

		const formatInt = (val) => Number(val || 0).toLocaleString();

		const showNotice = (el, msg, type) => {
			if (!el) return;
			el.textContent = msg;
			el.classList.remove('seo-web-notice--success', 'seo-web-notice--error');
			if (type === 'success') el.classList.add('seo-web-notice--success');
			else if (type === 'error') el.classList.add('seo-web-notice--error');
			el.hidden = false;
		};

		const saveNavSubTab = (subTab) => {
			try {
				const raw = window.localStorage.getItem(navStorageKey);
				const state = raw ? JSON.parse(raw) : {};
				state.blogSubTab = subTab;
				window.localStorage.setItem(navStorageKey, JSON.stringify(state));
			} catch (e) {
				// Ignore storage errors in private browsing.
			}
		};

		const activateBlogSubTab = (subTab) => {
			blogTabs.forEach((t) => {
				t.classList.toggle('nav-tab-active', t.getAttribute('data-blog-tab') === subTab);
			});
			blogPanels.forEach((p) => {
				p.hidden = p.id !== `seo-web-blog-panel-${subTab}`;
			});
			saveNavSubTab(subTab);
		};

		blogTabs.forEach((tab) => {
			tab.addEventListener('click', function () {
				const target = this.getAttribute('data-blog-tab') || 'overview';
				activateBlogSubTab(target);
			});
		});

		// Restore saved Blog sub-tab
		try {
			const raw = window.localStorage.getItem(navStorageKey);
			const state = raw ? JSON.parse(raw) : {};
			if (state && state.blogSubTab && document.getElementById(`seo-web-blog-panel-${state.blogSubTab}`)) {
				activateBlogSubTab(state.blogSubTab);
			}
		} catch (e) {
			// Ignore.
		}

		const syncRestOnlyVisibility = () => {
			const isRest = publishModeSel && publishModeSel.value === 'rest_api';
			restOnlyRows.forEach((row) => {
				row.hidden = !isRest;
			});
		};

		const syncSettingsUI = () => {
			const st = blogData.settings || {};
			if (publishModeSel && st.publish_mode) {
				publishModeSel.value = st.publish_mode;
			}
			syncRestOnlyVisibility();
			if (targetUrlEl) targetUrlEl.textContent = st.target_site_url || 'Chưa cấu hình URL Website';
			if (targetAdminEl) targetAdminEl.textContent = st.target_admin_url || '—';
			if (targetErrEl) {
				targetErrEl.textContent = st.target_site_error || '';
				targetErrEl.hidden = !st.target_site_error;
			}
			if (remotePassBadge) remotePassBadge.hidden = !st.has_remote_app_password;
			if (remotePassInput) remotePassInput.value = st.has_remote_app_password ? '************' : '';
			if (clearRemotePassCb) clearRemotePassCb.checked = false;
			if (driveFolderInput && st.drive_folder_id !== undefined) driveFolderInput.value = st.drive_folder_id || '';
			if (driveMaxInput && st.drive_max_images !== undefined) driveMaxInput.value = st.drive_max_images;
			if (driveReuseCb) driveReuseCb.checked = !!Number(st.drive_allow_reuse || 0);
			if (aiStatusPill) {
				aiStatusPill.textContent = st.has_ai_api_key ? 'Đã cấu hình' : 'Chưa cấu hình';
				aiStatusPill.classList.toggle('seo-web-ap-chip--ok', !!st.has_ai_api_key);
				aiStatusPill.classList.toggle('seo-web-ap-chip--warn', !st.has_ai_api_key);
			}
			if (aiProviderLabel) aiProviderLabel.textContent = st.ai_provider || 'fallback_seo_draft';
		};

		const appendCurrentAuthParams = (fd) => {
			if (publishModeSel) fd.set('publish_mode', publishModeSel.value);
			if (remoteUserInput) {
				remoteUserInput.value = remoteUserInput.value.trim();
				fd.set('remote_username', remoteUserInput.value);
			}
			if (remotePassInput) {
				const pw = remotePassInput.value.trim();
				fd.set('remote_app_password', pw);
			}
		};

		if (publishModeSel) {
			publishModeSel.addEventListener('change', syncRestOnlyVisibility);
		}

		const renderBlogOverview = () => {
			if (!overviewWrap) return;
			const q = Array.isArray(blogData.queue) ? blogData.queue : [];
			const counts = { idea: 0, writing: 0, wp_draft: 0, published: 0 };
			q.forEach((it) => { if (counts[it.status] !== undefined) counts[it.status]++; });
			const sugCnt = (blogData.suggestions && Array.isArray(blogData.suggestions.items)) ? blogData.suggestions.items.length : 0;
			const st = blogData.settings || {};
			const modeLabel = st.publish_mode === 'rest_api' ? 'WordPress REST API' : 'Nội bộ (Local)';
			const cronLabel = st.autoblog_enabled ? `Đang bật (${st.autoblog_frequency || 'daily'})` : 'Đang tắt';

			overviewWrap.innerHTML = `
				<section class="seo-web-kpi-grid seo-web-kpi-grid--4" style="margin-bottom:18px;">
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Tổng bài trong Queue</span><strong class="seo-web-kpi-card__value">${formatInt(q.length)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Ý tưởng / Đang biên soạn</span><strong class="seo-web-kpi-card__value">${formatInt(counts.idea)} / ${formatInt(counts.writing)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Bản nháp WP / Đã đăng</span><strong class="seo-web-kpi-card__value">${formatInt(counts.wp_draft)} / ${formatInt(counts.published)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Gợi ý chủ đề từ SEO</span><strong class="seo-web-kpi-card__value">${formatInt(sugCnt)}</strong></article>
				</section>
				<section class="seo-web-card">
					<div class="seo-web-card__header"><h3>Tóm tắt cấu hình xuất bản Website</h3></div>
					<div class="seo-web-card__body">
						<p><strong>Website đích:</strong> <code>${escapeHtml(st.target_site_url || 'Chưa cấu hình')}</code> &bull; <strong>WordPress Admin:</strong> <code>${escapeHtml(st.target_admin_url || '—')}</code></p>
						<p><strong>Chế độ xuất bản:</strong> <code>${escapeHtml(modeLabel)}</code> &bull; <strong>Trạng thái khi đẩy:</strong> <code>${escapeHtml(st.publish_status || 'draft')}</code> &bull; <strong>Auto-Blog WP-Cron:</strong> <code>${escapeHtml(cronLabel)}</code></p>
						<p><strong>Ngôn ngữ xuất bản:</strong> <code>English</code> (mặc định) &bull; <strong>AI Provider:</strong> <code>${escapeHtml(st.ai_provider || 'fallback_seo_draft')}</code></p>
					</div>
				</section>
			`;
		};

		const titleMeasureCanvas = document.createElement('canvas');
		const measureTextPx = (text, font) => {
			if (!text) return 0;
			const ctx = titleMeasureCanvas.getContext('2d');
			if (!ctx) return text.length * 9;
			ctx.font = font || '20px Arial, sans-serif';
			return Math.round(ctx.measureText(text).width);
		};

		const updateTitleCounter = () => {
			if (!bqTitleInput || !bqTitleCounter) return;
			const title = bqTitleInput.value || '';
			const kw = bqKwInput ? bqKwInput.value.trim() : '';
			const len = title.length;
			const px = measureTextPx(title, '20px Arial, sans-serif');
			const overLimit = len > 60 || px > 580;

			bqTitleCounter.textContent = `${len} / 60 ký tự • ${px} / 580px`;
			bqTitleCounter.classList.toggle('is-over', overLimit);

			if (!bqTitleWarn) return;
			const warnings = [];
			if (len > 60) warnings.push('Vượt quá 60 ký tự.');
			if (px > 580) warnings.push('Độ rộng vượt quá ~580px (có thể bị cắt trên Google).');
			if (title.trim() && kw && !title.toLowerCase().includes(kw.toLowerCase())) {
				warnings.push('Tiêu đề chưa chứa Focus Keyword.');
			}
			if (warnings.length) {
				bqTitleWarn.textContent = warnings.join(' ');
				bqTitleWarn.hidden = false;
			} else {
				bqTitleWarn.textContent = '';
				bqTitleWarn.hidden = true;
			}
		};

		const updateDescCounter = () => {
			if (!bqMetaDescInput || !bqDescCounter) return;
			const desc = bqMetaDescInput.value || '';
			const kw = bqKwInput ? bqKwInput.value.trim() : '';
			const len = desc.length;
			const px = measureTextPx(desc, '14px Arial, sans-serif');
			const overLimit = len > 160 || px > 920;

			bqDescCounter.textContent = `${len} / 160 ký tự • ${px} / 920px`;
			bqDescCounter.classList.toggle('is-over', overLimit);

			if (!bqDescWarn) return;
			const warnings = [];
			if (len > 160) warnings.push('Vượt quá 160 ký tự.');
			if (px > 920) warnings.push('Độ rộng vượt quá ~920px.');
			if (desc.trim() && kw && !desc.toLowerCase().includes(kw.toLowerCase())) {
				warnings.push('Meta Description chưa chứa Focus Keyword.');
			}
			if (warnings.length) {
				bqDescWarn.textContent = warnings.join(' ');
				bqDescWarn.hidden = false;
			} else {
				bqDescWarn.textContent = '';
				bqDescWarn.hidden = true;
			}
		};

		if (bqTitleInput) bqTitleInput.addEventListener('input', updateTitleCounter);
		if (bqMetaDescInput) bqMetaDescInput.addEventListener('input', updateDescCounter);
		if (bqKwInput) {
			bqKwInput.addEventListener('input', function () {
				updateTitleCounter();
				updateDescCounter();
			});
		}

		let currentMetaSuggestions = [];
		if (bqSuggestTitleBtn && bqTitleInput) {
			bqSuggestTitleBtn.addEventListener('click', function () {
				const kw = bqKwInput ? bqKwInput.value.trim() : '';
				if (!kw) {
					showNotice(queueNotice, 'Vui lòng nhập Focus Keyword trước khi gợi ý Meta Title & Description.', 'error');
					if (bqKwInput) bqKwInput.focus();
					return;
				}
				const fd = new FormData();
				fd.append('action', 'seo_web_blog_suggest_meta');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				fd.append('focus_keyword', kw);
				fd.append('secondary_keywords', bqSecInput ? bqSecInput.value.trim() : '');
				const bqBlogTypeSel = document.getElementById('seo_web_bq_blog_type');
				fd.append('topic_cluster', bqClusterInput ? bqClusterInput.value.trim() : '');
				if (bqBlogTypeSel) fd.append('blog_type', bqBlogTypeSel.value || 'auto');

				bqSuggestTitleBtn.disabled = true;
				const orig = bqSuggestTitleBtn.textContent;
				bqSuggestTitleBtn.textContent = 'Đang phân tích & gợi ý...';

				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (!res || !res.success || !res.data || !Array.isArray(res.data.suggestions)) {
							showNotice(queueNotice, (res && res.data && res.data.message) || 'Không thể tạo gợi ý Meta SEO.', 'error');
							return;
						}
						currentMetaSuggestions = res.data.suggestions;
						const sources = Array.isArray(res.data.sources) ? res.data.sources : [];
						const modeLabel = res.data.mode === 'ai' ? 'AI + Dữ liệu SEO' : 'Quy tắc thông minh + Dữ liệu SEO';
						if (bqMetaSugWrap) {
							bqMetaSugWrap.innerHTML = `
								<div class="seo-web-bq-meta-sug-head">
									<strong>Đề xuất (${escapeHtml(modeLabel)}):</strong>
									<div class="description">${sources.map((s) => `&bull; ${escapeHtml(s)}`).join('<br>')}</div>
								</div>
								<div class="seo-web-bq-meta-sug-list">
									${currentMetaSuggestions.map((s, idx) => `
										<div class="seo-web-bq-meta-sug-item">
											<div>
												<span class="seo-web-ap-chip seo-web-ap-chip--ok">${escapeHtml(s.angle || 'SEO')}</span>
												<strong>${escapeHtml(s.title)}</strong>
												<div class="description">${escapeHtml(s.meta_description)}</div>
												<div class="description" style="margin-top:2px;font-size:11px;">
													${escapeHtml(String(s.char_count || (s.meta_description || '').length))} / 155 ký tự &bull; ${escapeHtml(String(s.pixel_width || 0))} / ${escapeHtml(String(s.max_pixel || 920))}px
												</div>
											</div>
											<button type="button" class="button button-small seo-web-bq-apply-meta-btn" data-meta-idx="${idx}">Áp dụng</button>
										</div>
									`).join('')}
								</div>
							`;
							bqMetaSugWrap.hidden = false;
						}
					})
					.catch(() => showNotice(queueNotice, 'Lỗi kết nối khi tạo gợi ý Meta SEO.', 'error'))
					.finally(() => {
						bqSuggestTitleBtn.disabled = false;
						bqSuggestTitleBtn.textContent = orig;
					});
			});
		}
		if (bqMetaSugWrap) {
			bqMetaSugWrap.addEventListener('click', function (e) {
				const applyBtn = e.target.closest('.seo-web-bq-apply-meta-btn');
				if (!applyBtn) return;
				const idx = Number(applyBtn.getAttribute('data-meta-idx'));
				const picked = currentMetaSuggestions[idx];
				if (!picked) return;
				if (bqTitleInput) bqTitleInput.value = picked.title || '';
				if (bqMetaDescInput) bqMetaDescInput.value = picked.meta_description || '';
				updateTitleCounter();
				updateDescCounter();
			});
		}
		updateTitleCounter();
		updateDescCounter();

		const getSelectedCatIds = () => {
			if (!bqCatsBox) return [];
			return Array.from(bqCatsBox.querySelectorAll('input[name="category_ids[]"]:checked')).map((el) => String(el.value));
		};

		const renderCategoriesPicker = (preserveIds) => {
			const cats = Array.isArray(blogData.categories) ? blogData.categories : [];
			const selected = Array.isArray(preserveIds) ? preserveIds.map(String) : getSelectedCatIds();
			const searchQ = bqCatSearch ? bqCatSearch.value.trim().toLowerCase() : '';

			if (bqCatFilter) {
				const prevFilter = bqCatFilter.value || 'all';
				const opts = [
					'<option value="all">Tất cả chuyên mục</option>',
					'<option value="none">Chưa chọn chuyên mục</option>',
				];
				const seen = {};
				cats.forEach((c) => {
					const cid = String(c.id);
					seen[cid] = true;
					opts.push(`<option value="${escapeHtml(cid)}">${escapeHtml(c.label_path || c.name)}</option>`);
				});
				(Array.isArray(blogData.queue) ? blogData.queue : []).forEach((it) => {
					const cids = Array.isArray(it.category_ids) ? it.category_ids : [];
					const cnames = Array.isArray(it.category_names) ? it.category_names : [];
					cids.forEach((cid, idx) => {
						const k = String(cid);
						if (!seen[k]) {
							seen[k] = true;
							opts.push(`<option value="${escapeHtml(k)}">${escapeHtml(cnames[idx] || ('Category #' + k))}</option>`);
						}
					});
				});
				bqCatFilter.innerHTML = opts.join('');
				if (Array.from(bqCatFilter.options).some((o) => o.value === prevFilter)) {
					bqCatFilter.value = prevFilter;
				}
			}

			if (!bqCatsBox) return;

			if (!cats.length) {
				const err = blogData.categories_error
					? `<span style="color:#b32d2e;">${escapeHtml(blogData.categories_error)}</span>`
					: 'Chưa có danh mục nào (hoặc bấm "Làm mới danh mục" sau khi cấu hình kết nối).';
				bqCatsBox.innerHTML = `<p class="description">${err}</p>`;
				if (bqCatsStatus) bqCatsStatus.textContent = '';
				return;
			}

			const filtered = searchQ
				? cats.filter((c) => (c.label_path || c.name || '').toLowerCase().includes(searchQ))
				: cats;

			if (!filtered.length) {
				bqCatsBox.innerHTML = '<p class="description">Không tìm thấy chuyên mục phù hợp.</p>';
				return;
			}

			bqCatsBox.innerHTML = filtered.map((c) => {
				const cid = String(c.id);
				const checked = selected.includes(cid) ? 'checked' : '';
				const depth = Number(c.depth || 0);
				const padLeft = depth * 18;
				return `
					<label class="seo-web-bq-cat-item" style="padding-left:${padLeft}px;">
						<input type="checkbox" name="category_ids[]" value="${escapeHtml(cid)}" ${checked} />
						<span>${escapeHtml(c.label_path || c.name)}</span>
						<span class="description">(${formatInt(c.count || 0)})</span>
					</label>
				`;
			}).join('');

			if (bqCatsStatus) {
				bqCatsStatus.textContent = `Đã tải ${cats.length} chuyên mục từ website đích (lưu cache để mở trang nhanh).`;
			}
		};

		const renderQueueList = () => {
			if (!queueListWrap) return;
			let list = Array.isArray(blogData.queue) ? blogData.queue.slice() : [];
			if (queueBadge) queueBadge.textContent = String(list.length);

			const stVal = bqStatusFilter ? bqStatusFilter.value : 'all';
			const catVal = bqCatFilter ? bqCatFilter.value : 'all';
			const searchVal = bqSearch ? bqSearch.value.trim().toLowerCase() : '';

			if (stVal !== 'all') list = list.filter((it) => it.status === stVal);
			if (catVal === 'none') {
				list = list.filter((it) => !Array.isArray(it.category_ids) || !it.category_ids.length);
			} else if (catVal !== 'all') {
				list = list.filter((it) => Array.isArray(it.category_ids) && it.category_ids.map(String).includes(String(catVal)));
			}
			if (searchVal) {
				list = list.filter((it) =>
					(it.title || '').toLowerCase().includes(searchVal)
					|| (it.focus_keyword || '').toLowerCase().includes(searchVal)
					|| (it.topic_cluster || '').toLowerCase().includes(searchVal)
				);
			}

			if (!list.length) {
				queueListWrap.innerHTML = '<p>Chưa có bài viết nào trong Blog Queue khớp bộ lọc.</p>';
				return;
			}

			const statusOpts = [
				{ value: 'idea', label: 'Ý tưởng' },
				{ value: 'writing', label: 'Đang biên soạn' },
				{ value: 'wp_draft', label: 'Bản nháp WP' },
				{ value: 'published', label: 'Đã đăng' },
			];
			const blogTypeSelectEl = document.getElementById('seo_web_bq_blog_type');
			const blogTypeOptionsList = blogTypeSelectEl
				? Array.from(blogTypeSelectEl.options).map((o) => ({ value: o.value, label: o.textContent.trim() }))
				: [];

			queueListWrap.innerHTML = `
				<div class="seo-web-table-wrap">
					<table class="widefat striped seo-web-data-table">
						<thead>
							<tr>
								<th>Tiêu đề &amp; Focus Keyword</th>
								<th>Chuyên mục (Categories)</th>
								<th>Trạng thái</th>
								<th>Thao tác</th>
							</tr>
						</thead>
						<tbody>
							${list.map((it) => {
								const opts = statusOpts.map((o) => `<option value="${o.value}" ${it.status === o.value ? 'selected' : ''}>${o.label}</option>`).join('');
								const currentBt = it.blog_type || 'auto';
								const btOptsHtml = blogTypeOptionsList.length
									? blogTypeOptionsList.map((bt) => `<option value="${escapeHtml(bt.value)}" ${currentBt === bt.value ? 'selected' : ''}>${escapeHtml(bt.label)}</option>`).join('')
									: `<option value="${escapeHtml(currentBt)}" selected>${escapeHtml(it.blog_type_label || currentBt)}</option>`;
								const wpLink = it.wp_edit_url
									? `<a href="${escapeHtml(it.wp_edit_url)}" target="_blank" rel="noopener noreferrer" class="button button-small">Mở WP Editor</a>`
									: (it.wp_post_url ? `<a href="${escapeHtml(it.wp_post_url)}" target="_blank" rel="noopener noreferrer" class="button button-small">Xem bài</a>` : '');
								const pushBtn = (it.status === 'idea' || it.status === 'writing')
									? `<button type="button" class="button button-small button-primary seo-web-bq-push-btn" data-bq-id="${escapeHtml(it.id)}">Tạo &amp; Đẩy bài ngay</button>`
									: '';
								const catNames = Array.isArray(it.category_names) && it.category_names.length
									? it.category_names
									: (Array.isArray(it.category_ids) && it.category_ids.length ? it.category_ids.map((id) => '#' + id) : []);
								const catCell = catNames.length
									? catNames.map((n) => `<span class="seo-web-ap-chip seo-web-ap-chip--ok">${escapeHtml(n)}</span>`).join(' ')
									: '<span class="description">Mặc định WP</span>';
								return `
									<tr data-bq-id="${escapeHtml(it.id)}">
										<td>
											<strong>${escapeHtml(it.title)}</strong>
											${it.focus_keyword ? `<div><code>${escapeHtml(it.focus_keyword)}</code></div>` : ''}
											<div style="margin-top:4px;">
												<select class="seo-web-bq-blogtype-sel" data-bq-id="${escapeHtml(it.id)}" aria-label="Loại Blog" style="max-width:100%;font-size:12px;">${btOptsHtml}</select>
											</div>
											${it.meta_description ? `<div class="description">Meta Desc: ${escapeHtml(it.meta_description)}</div>` : ''}
											${it.topic_cluster ? `<div class="description">Cluster: ${escapeHtml(it.topic_cluster)}</div>` : ''}
											${it.notes ? `<div class="description">${escapeHtml(it.notes)}</div>` : ''}
										</td>
										<td>${catCell}</td>
										<td><select class="seo-web-bq-status-sel" data-bq-id="${escapeHtml(it.id)}">${opts}</select></td>
										<td>
											<div class="seo-web-ap-card__controls">
												${pushBtn}
												${wpLink}
												<button type="button" class="button button-small button-link-delete seo-web-bq-del-btn" data-bq-id="${escapeHtml(it.id)}">Xóa</button>
											</div>
										</td>
									</tr>
								`;
							}).join('')}
						</tbody>
					</table>
				</div>
			`;
		};

		const renderSuggestions = () => {
			if (!suggestionsWrap) return;
			const sug = blogData.suggestions || {};
			if (!sug.has_seo_data) {
				suggestionsWrap.innerHTML = '<p class="description">Chưa có dữ liệu SEO trong cache cho website này. Hãy tải Tab SEO trước để hệ thống phân tích gợi ý chủ đề.</p>';
				return;
			}
			const items = Array.isArray(sug.items) ? sug.items : [];
			if (!items.length) {
				suggestionsWrap.innerHTML = '<p class="description">Không có gợi ý chủ đề mới (hoặc các từ khóa tiềm năng đã nằm trong Blog Queue / danh sách Cannibalization).</p>';
				return;
			}

			suggestionsWrap.innerHTML = `
				<div class="seo-web-table-wrap">
					<table class="widefat striped seo-web-data-table">
						<thead>
							<tr>
								<th>Focus Keyword</th>
								<th class="num">Impressions</th>
								<th class="num">Clicks</th>
								<th class="num">Vị trí TB</th>
								<th>Lý do đề xuất &amp; Intent</th>
								<th>Thao tác</th>
							</tr>
						</thead>
						<tbody>
							${items.map((s, idx) => `
								<tr>
									<td><strong><code>${escapeHtml(s.focus_keyword)}</code></strong>${s.url ? `<div class="description">${escapeHtml(s.url)}</div>` : ''}</td>
									<td class="num">${formatInt(s.impressions)}</td>
									<td class="num">${formatInt(s.clicks)}</td>
									<td class="num">${Number(s.position || 0).toFixed(1)}</td>
									<td>${escapeHtml(s.reason)} <span class="seo-web-ap-chip seo-web-ap-chip--ok">${escapeHtml(s.search_intent || 'Informational')}</span></td>
									<td><button type="button" class="button button-small seo-web-bq-add-sug-btn" data-sug-idx="${idx}">+ Thêm vào Queue</button></td>
								</tr>
							`).join('')}
						</tbody>
					</table>
				</div>
			`;
		};

		const renderAutoblog = () => {
			if (!autoblogWrap) return;
			const list = Array.isArray(blogData.autoblog) ? blogData.autoblog : [];
			const logs = Array.isArray(blogData.autoblog_logs) ? blogData.autoblog_logs : [];
			const st = blogData.settings || {};
			const modeText = st.publish_mode === 'rest_api' ? 'WordPress REST API' : 'Nội bộ (local)';

			autoblogWrap.innerHTML = `
				<div class="seo-web-info-banner">
					<strong>Auto-Blog Engine đang hoạt động:</strong> Chế độ xuất bản <code>${escapeHtml(modeText)}</code> &bull; Trạng thái bài đẩy: <code>${escapeHtml(st.publish_status || 'draft')}</code> &bull; Nguồn nội dung: <code>${escapeHtml(st.ai_provider || 'fallback_seo_draft')}</code>.
				</div>
				<section class="seo-web-card">
					<div class="seo-web-card__header"><h3>Trạng thái 6 cấu phần Auto-Blog</h3></div>
					<div class="seo-web-card__body">
						<div class="seo-web-table-wrap">
							<table class="widefat striped seo-web-data-table">
								<thead><tr><th>Cấu phần</th><th>Trạng thái</th><th>Ghi chú kỹ thuật</th></tr></thead>
								<tbody>
									${list.map((row) => `
										<tr>
											<td><strong>${escapeHtml(row.title)}</strong></td>
											<td><span class="seo-web-ap-chip seo-web-ap-chip--${escapeHtml(row.tone === 'ok' ? 'ok' : (row.tone === 'warn' ? 'warn' : 'err'))}">${escapeHtml(row.status)}</span></td>
											<td>${escapeHtml(row.note)}</td>
										</tr>
									`).join('')}
								</tbody>
							</table>
						</div>
					</div>
				</section>
			`;

			if (autoblogLogsWrap) {
				autoblogLogsWrap.innerHTML = `
					<section class="seo-web-card">
						<div class="seo-web-card__header">
							<h3>Nhật ký Auto-Blog gần đây</h3>
							<p>Lưu tối đa 30 lượt xử lý gần nhất (thủ công, chạy thử hoặc WP-Cron).</p>
						</div>
						<div class="seo-web-card__body">
							${logs.length ? `
								<div class="seo-web-table-wrap">
									<table class="widefat striped seo-web-data-table">
										<thead><tr><th>Thời gian</th><th>Nguồn</th><th>Tiêu đề</th><th>Chế độ</th><th>Kết quả</th><th>Chi tiết</th></tr></thead>
										<tbody>
											${logs.map((lg) => `
												<tr>
													<td>${escapeHtml(lg.time || '—')}</td>
													<td><code>${escapeHtml(lg.trigger || 'manual')}</code></td>
													<td>${escapeHtml(lg.title || '—')}</td>
													<td><code>${escapeHtml(lg.mode || 'local')}</code></td>
													<td><span class="seo-web-ap-chip seo-web-ap-chip--${lg.status === 'success' ? 'ok' : 'err'}">${lg.status === 'success' ? 'Thành công' : 'Lỗi'}</span></td>
													<td>
														${escapeHtml(lg.message || '')}
														${lg.post_url ? ` <a href="${escapeHtml(lg.post_url)}" target="_blank" rel="noopener noreferrer">Xem bài</a>` : ''}
													</td>
												</tr>
											`).join('')}
										</tbody>
									</table>
								</div>
							` : '<p class="description">Chưa có nhật ký thực thi Auto-Blog nào.</p>'}
						</div>
					</section>
				`;
			}
		};

		const loadBlogData = () => {
			if (!webId || webId === '0') return;
			const dateSelect = document.getElementById('seo-web-date-range');
			const fd = new FormData();
			fd.append('action', 'seo_web_blog_get_data');
			fd.append('nonce', config.nonce || '');
			fd.append('web_id', webId);
			fd.append('date_range', dateSelect ? dateSelect.value : '28');

			fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
				.then((r) => r.json())
				.then((res) => {
					if (res && res.success && res.data) {
						blogLoaded = true;
						blogData = res.data;
						syncSettingsUI();
						renderBlogOverview();
						renderCategoriesPicker();
						renderQueueList();
						renderSuggestions();
						renderAutoblog();
					}
				});
		};

		document.addEventListener('seoWebBlogTabOpened', function () {
			if (!blogLoaded) loadBlogData();
		});

		// If user landed directly on Blog tab from saved state, load immediately.
		if (!blogPanel.hidden) {
			loadBlogData();
		}

		if (settingsForm) {
			settingsForm.addEventListener('submit', function (e) {
				e.preventDefault();
				const fd = new FormData(settingsForm);
				fd.append('action', 'seo_web_blog_save_settings');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);

				const btn = document.getElementById('seo-web-blog-save-settings-btn');
				if (btn) btn.disabled = true;

				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data) {
							blogData.settings = res.data.settings;
							syncSettingsUI();
							renderBlogOverview();
							loadBlogData();
							showNotice(settingsNotice, res.data.message || 'Đã lưu.', 'success');
						} else {
							showNotice(settingsNotice, (res && res.data && res.data.message) || 'Lưu thất bại.', 'error');
						}
					})
					.finally(() => { if (btn) btn.disabled = false; });
			});
		}

		if (addForm) {
			addForm.addEventListener('submit', function (e) {
				e.preventDefault();
				const fd = new FormData(addForm);
				fd.append('action', 'seo_web_blog_queue_add');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				appendCurrentAuthParams(fd);

				const btn = document.getElementById('seo-web-blog-add-btn');
				if (btn) btn.disabled = true;

				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.item) {
							blogData.queue.unshift(res.data.item);
							addForm.reset();
							updateTitleCounter();
							updateDescCounter();
							if (bqMetaSugWrap) {
								bqMetaSugWrap.innerHTML = '';
								bqMetaSugWrap.hidden = true;
							}
							renderQueueList();
							renderBlogOverview();
							showNotice(queueNotice, res.data.message || 'Đã thêm vào Queue.', 'success');
						} else {
							showNotice(queueNotice, (res && res.data && res.data.message) || 'Không thể thêm.', 'error');
						}
					})
					.finally(() => { if (btn) btn.disabled = false; });
			});
		}

		if (bqSearch) bqSearch.addEventListener('input', renderQueueList);
		if (bqStatusFilter) bqStatusFilter.addEventListener('change', renderQueueList);
		if (bqCatFilter) bqCatFilter.addEventListener('change', renderQueueList);
		if (bqCatSearch) bqCatSearch.addEventListener('input', () => renderCategoriesPicker());
		if (bqRefreshCatsBtn) {
			bqRefreshCatsBtn.addEventListener('click', function () {
				const selected = getSelectedCatIds();
				const fd = new FormData();
				fd.append('action', 'seo_web_blog_get_categories');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				fd.append('force_refresh', '1');
				appendCurrentAuthParams(fd);
				bqRefreshCatsBtn.disabled = true;
				const orig = bqRefreshCatsBtn.textContent;
				bqRefreshCatsBtn.textContent = 'Đang làm mới...';
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data) {
							blogData.categories = res.data.categories || [];
							blogData.categories_error = '';
							renderCategoriesPicker(selected);
							showNotice(queueNotice, res.data.message || 'Đã làm mới danh mục.', 'success');
						} else {
							blogData.categories_error = (res && res.data && res.data.message) || 'Không thể tải danh mục.';
							renderCategoriesPicker(selected);
							showNotice(queueNotice, blogData.categories_error, 'error');
						}
					})
					.catch(() => showNotice(queueNotice, 'Lỗi kết nối khi làm mới danh mục.', 'error'))
					.finally(() => {
						bqRefreshCatsBtn.disabled = false;
						bqRefreshCatsBtn.textContent = orig;
					});
			});
		}
		if (queueListWrap) {
			queueListWrap.addEventListener('change', function (e) {
				const btSel = e.target.closest('.seo-web-bq-blogtype-sel');
				if (btSel) {
					const itemId = btSel.getAttribute('data-bq-id');
					const fd = new FormData();
					fd.append('action', 'seo_web_blog_queue_update');
					fd.append('nonce', config.nonce || '');
					fd.append('item_id', itemId);
					fd.append('blog_type', btSel.value);
					btSel.disabled = true;
					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data && res.data.item) {
								const idx = blogData.queue.findIndex((i) => String(i.id) === String(itemId));
								if (idx !== -1) blogData.queue[idx] = res.data.item;
								showNotice(queueNotice, 'Đã cập nhật Loại Blog cho bài viết.', 'success');
							}
						})
						.finally(() => { btSel.disabled = false; });
					return;
				}
				const sel = e.target.closest('.seo-web-bq-status-sel');
				if (!sel) return;
				const itemId = sel.getAttribute('data-bq-id');
				const fd = new FormData();
				fd.append('action', 'seo_web_blog_queue_update');
				fd.append('nonce', config.nonce || '');
				fd.append('item_id', itemId);
				fd.append('status', sel.value);
				sel.disabled = true;
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.item) {
							const idx = blogData.queue.findIndex((i) => String(i.id) === String(itemId));
							if (idx !== -1) blogData.queue[idx] = res.data.item;
							renderBlogOverview();
						}
					})
					.finally(() => { sel.disabled = false; });
			});

			queueListWrap.addEventListener('click', function (e) {
				const pushBtn = e.target.closest('.seo-web-bq-push-btn');
				if (pushBtn) {
					const itemId = pushBtn.getAttribute('data-bq-id');
					const fd = new FormData();
					fd.append('action', 'seo_web_autoblog_push_item');
					fd.append('nonce', config.nonce || '');
					fd.append('item_id', itemId);
					appendCurrentAuthParams(fd);
					pushBtn.disabled = true;
					const origText = pushBtn.textContent;
					pushBtn.textContent = 'Đang xử lý...';
					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data) {
								showNotice(queueNotice, res.data.message || 'Đã tạo & đẩy bài viết thành công.', 'success');
								loadBlogData();
							} else {
								showNotice(queueNotice, (res && res.data && res.data.message) || 'Đẩy bài thất bại.', 'error');
								loadBlogData();
							}
						})
						.catch(() => {
							showNotice(queueNotice, 'Lỗi kết nối khi đẩy bài viết.', 'error');
						})
						.finally(() => {
							pushBtn.disabled = false;
							pushBtn.textContent = origText;
						});
					return;
				}

				const delBtn = e.target.closest('.seo-web-bq-del-btn');
				if (!delBtn) return;
				if (!window.confirm('Bạn có chắc muốn xóa bài viết này khỏi Blog Queue không?')) return;
				const itemId = delBtn.getAttribute('data-bq-id');
				const fd = new FormData();
				fd.append('action', 'seo_web_blog_queue_delete');
				fd.append('nonce', config.nonce || '');
				fd.append('item_id', itemId);
				delBtn.disabled = true;
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success) {
							blogData.queue = blogData.queue.filter((i) => String(i.id) !== String(itemId));
							renderQueueList();
							renderBlogOverview();
						}
					})
					.finally(() => { delBtn.disabled = false; });
			});
		}

		if (suggestionsWrap) {
			suggestionsWrap.addEventListener('click', function (e) {
				const addSugBtn = e.target.closest('.seo-web-bq-add-sug-btn');
				if (!addSugBtn) return;
				const idx = Number(addSugBtn.getAttribute('data-sug-idx'));
				const sugItem = blogData.suggestions && blogData.suggestions.items && blogData.suggestions.items[idx];
				if (!sugItem) return;

				const fd = new FormData();
				const sugKw = String(sugItem.focus_keyword || '').trim();
				const autoMetaDesc = sugKw
					? `Discover ${sugKw}: practical local tips, Quick Facts, and travel advice for Vietnam visitors. Plan smarter today.`.slice(0, 158)
					: '';
				fd.append('action', 'seo_web_blog_queue_add');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				fd.append('title', sugKw);
				fd.append('focus_keyword', sugKw);
				fd.append('meta_description', autoMetaDesc);
				fd.append('search_intent', sugItem.search_intent || 'Informational');
				fd.append('related_landing_page', sugItem.url || '');
				fd.append('notes', sugItem.reason || '');
				fd.append('priority', sugItem.priority || 'medium');
				appendCurrentAuthParams(fd);

				addSugBtn.disabled = true;
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.item) {
							blogData.queue.unshift(res.data.item);
							blogData.suggestions.items.splice(idx, 1);
							renderQueueList();
							renderSuggestions();
							renderBlogOverview();
							showNotice(queueNotice, res.data.message || 'Đã thêm gợi ý vào Blog Queue.', 'success');
						} else {
							showNotice(queueNotice, (res && res.data && res.data.message) || 'Không thể thêm.', 'error');
						}
					})
					.finally(() => { addSugBtn.disabled = false; });
			});
		}
		if (testConnBtn && settingsForm) {
			testConnBtn.addEventListener('click', function () {
				const fd = new FormData(settingsForm);
				fd.append('action', 'seo_web_blog_test_connection');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				appendCurrentAuthParams(fd);
				testConnBtn.disabled = true;
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data) {
							showNotice(connNotice, res.data.message || 'Kết nối thành công.', 'success');
						} else {
							showNotice(connNotice, (res && res.data && res.data.message) || 'Kiểm tra kết nối thất bại.', 'error');
						}
					})
					.catch(() => showNotice(connNotice, 'Lỗi kết nối máy chủ.', 'error'))
					.finally(() => { testConnBtn.disabled = false; });
			});
		}

		if (testDriveBtn) {
			testDriveBtn.addEventListener('click', function () {
				const fd = new FormData();
				fd.append('action', 'seo_web_blog_test_drive');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				fd.append('drive_folder_id', driveFolderInput ? driveFolderInput.value.trim() : '');
				testDriveBtn.disabled = true;
				const orig = testDriveBtn.textContent;
				testDriveBtn.textContent = 'Đang kiểm tra...';
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data) {
							showNotice(driveNotice, res.data.message || 'Kết nối Google Drive thành công.', 'success');
						} else {
							showNotice(driveNotice, (res && res.data && res.data.message) || 'Kiểm tra thư mục Drive thất bại.', 'error');
						}
					})
					.catch(() => showNotice(driveNotice, 'Lỗi kết nối khi kiểm tra Google Drive.', 'error'))
					.finally(() => {
						testDriveBtn.disabled = false;
						testDriveBtn.textContent = orig;
					});
			});
		}

		if (runTestBtn) {
			runTestBtn.addEventListener('click', function () {
				const fd = new FormData();
				fd.append('action', 'seo_web_autoblog_run_test');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				appendCurrentAuthParams(fd);
				runTestBtn.disabled = true;
				const origText = runTestBtn.textContent;
				runTestBtn.textContent = 'Đang chạy thử...';
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data) {
							showNotice(runTestNotice, res.data.message || 'Chạy thử Auto-Blog thành công.', 'success');
							loadBlogData();
						} else {
							showNotice(runTestNotice, (res && res.data && res.data.message) || 'Chạy thử thất bại.', 'error');
							loadBlogData();
						}
					})
					.catch(() => showNotice(runTestNotice, 'Lỗi kết nối khi chạy thử Auto-Blog.', 'error'))
					.finally(() => {
						runTestBtn.disabled = false;
						runTestBtn.textContent = origText;
					});
			});
		}
	});
})();
