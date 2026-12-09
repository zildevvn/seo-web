(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		const config = window.seoWebAdmin || {};
		const i18n = config.i18n || {};

		const showNotice = (el, message, type) => {
			if (!el) return;
			el.textContent = message;
			el.classList.remove('seo-web-notice--success', 'seo-web-notice--error');
			if (type === 'success') {
				el.classList.add('seo-web-notice--success');
			} else if (type === 'error') {
				el.classList.add('seo-web-notice--error');
			}
			el.hidden = false;
		};

		const postAjax = (action, formData) => {
			const payload = formData instanceof FormData ? formData : new FormData();
			payload.append('action', action);
			payload.append('nonce', config.nonce || '');

			return fetch(config.ajaxUrl || '', {
				method: 'POST',
				credentials: 'same-origin',
				body: payload,
			}).then((res) => res.json());
		};

		// 1. Settings Tabs (WAI-ARIA Tabs + Keyboard Navigation)
		const tabList = Array.from(document.querySelectorAll('.seo-web-tabs .nav-tab'));
		const panels = document.querySelectorAll('.seo-web-tab-panel');

		const activateTab = (tabName, shouldFocus) => {
			tabList.forEach((tab) => {
				const isMatch = tab.getAttribute('data-tab') === tabName;
				tab.classList.toggle('nav-tab-active', isMatch);
				tab.setAttribute('aria-selected', isMatch ? 'true' : 'false');
				tab.setAttribute('tabindex', isMatch ? '0' : '-1');
				if (isMatch && shouldFocus) {
					tab.focus();
				}
			});

			panels.forEach((panel) => {
				const isMatch = panel.id === 'tab-' + tabName;
				panel.classList.toggle('is-active', isMatch);
				panel.hidden = !isMatch;
			});
		};

		tabList.forEach((tab, index) => {
			tab.addEventListener('click', function (e) {
				e.preventDefault();
				const tabName = this.getAttribute('data-tab');
				if (tabName) {
					activateTab(tabName, false);
				}
			});

			tab.addEventListener('keydown', function (e) {
				let targetIndex = null;
				if (e.key === 'ArrowRight') {
					targetIndex = (index + 1) % tabList.length;
				} else if (e.key === 'ArrowLeft') {
					targetIndex = (index - 1 + tabList.length) % tabList.length;
				} else if (e.key === 'Home') {
					targetIndex = 0;
				} else if (e.key === 'End') {
					targetIndex = tabList.length - 1;
				}

				if (targetIndex !== null && tabList[targetIndex]) {
					e.preventDefault();
					const targetName = tabList[targetIndex].getAttribute('data-tab');
					if (targetName) {
						activateTab(targetName, true);
					}
				}
			});
		});

		// 2. Service Account JSON Upload
		const fileInput = document.getElementById('seo-web-json-file');
		const uploadBtn = document.getElementById('seo-web-upload-btn');
		const clearBtn = document.getElementById('seo-web-clear-btn');
		const uploadNotice = document.getElementById('seo-web-upload-notice');
		const credBadge = document.getElementById('seo-web-cred-badge');
		const credSummary = document.getElementById('seo-web-cred-summary');
		const credProject = document.getElementById('seo-web-cred-project');
		const credEmail = document.getElementById('seo-web-cred-email');
		const credUpdated = document.getElementById('seo-web-cred-updated');

		if (uploadBtn && fileInput) {
			uploadBtn.addEventListener('click', function () {
				const file = fileInput.files && fileInput.files[0];
				if (!file) {
					showNotice(uploadNotice, i18n.selectFile || 'Vui lòng chọn tệp Service Account .json hợp lệ.', 'error');
					return;
				}

				uploadBtn.disabled = true;
				uploadBtn.classList.add('is-loading');
				showNotice(uploadNotice, i18n.uploading || 'Đang tải lên và xác thực JSON key...', '');

				const formData = new FormData();
				formData.append('json_file', file);

				postAjax('seo_web_upload_json', formData)
					.then((res) => {
						if (res && res.success && res.data) {
							const creds = res.data.credentials || {};
							if (credProject) credProject.textContent = creds.project_id || '';
							if (credEmail) credEmail.textContent = creds.client_email || '';
							if (credUpdated) credUpdated.textContent = creds.updated_at || '';
							if (credSummary) credSummary.hidden = false;
							if (clearBtn) clearBtn.hidden = false;
							if (credBadge) {
								credBadge.textContent = i18n.configured || 'Đã cấu hình';
								credBadge.classList.remove('seo-web-badge--paused');
								credBadge.classList.add('seo-web-badge--active');
							}
							fileInput.value = '';
							showNotice(uploadNotice, res.data.message || i18n.saved || 'Đã lưu.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : (i18n.uploadFailed || 'Tải lên thất bại.');
							showNotice(uploadNotice, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(uploadNotice, i18n.requestFailed || 'Yêu cầu thất bại.', 'error');
					})
					.finally(() => {
						uploadBtn.disabled = false;
						uploadBtn.classList.remove('is-loading');
					});
			});
		}

		// 3. Clear Stored Credentials
		if (clearBtn) {
			clearBtn.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmClear || 'Bạn có chắc muốn xóa thông tin Google Service Account đã lưu không?')) {
					return;
				}

				clearBtn.disabled = true;
				showNotice(uploadNotice, i18n.clearing || 'Đang xóa thông tin xác thực...', '');

				postAjax('seo_web_clear_credentials')
					.then((res) => {
						if (res && res.success) {
							if (credSummary) credSummary.hidden = true;
							clearBtn.hidden = true;
							if (credBadge) {
								credBadge.textContent = i18n.notConfigured || 'Chưa cấu hình';
								credBadge.classList.remove('seo-web-badge--active');
								credBadge.classList.add('seo-web-badge--paused');
							}
							showNotice(uploadNotice, (res.data && res.data.message) || i18n.removed || 'Đã xóa.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : (i18n.actionFailed || 'Thao tác thất bại.');
							showNotice(uploadNotice, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(uploadNotice, i18n.requestFailed || 'Yêu cầu thất bại.', 'error');
					})
					.finally(() => {
						clearBtn.disabled = false;
					});
			});
		}

		// 4. Connection Tests (GSC & GA4)
		const bindConnectionTest = (btnId, resultId, action, extraDataFn) => {
			const btn = document.getElementById(btnId);
			const resultEl = document.getElementById(resultId);
			if (!btn || !resultEl) return;

			btn.addEventListener('click', function () {
				btn.disabled = true;
				btn.classList.add('is-loading');
				showNotice(resultEl, i18n.testing || 'Đang kiểm tra kết nối...', '');

				const formData = new FormData();
				if (typeof extraDataFn === 'function') {
					extraDataFn(formData);
				}

				postAjax(action, formData)
					.then((res) => {
						if (res && res.success && res.data) {
							showNotice(resultEl, res.data.message || i18n.success || 'Thành công.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : (i18n.connectionFailed || 'Kết nối thất bại.');
							showNotice(resultEl, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(resultEl, i18n.requestFailed || 'Yêu cầu thất bại.', 'error');
					})
					.finally(() => {
						btn.disabled = false;
						btn.classList.remove('is-loading');
					});
			});
		};

		bindConnectionTest('seo-web-test-gsc-btn', 'seo-web-gsc-result', 'seo_web_test_gsc');
		bindConnectionTest('seo-web-test-ga4-btn', 'seo-web-ga4-result', 'seo_web_test_ga4', (formData) => {
			const ga4Input = document.getElementById('seo_web_default_ga4');
			if (ga4Input && ga4Input.value.trim()) {
				formData.append('property_id', ga4Input.value.trim());
			}
		});
		bindConnectionTest('seo-web-test-ai-btn', 'seo-web-ai-result', 'seo_web_test_ai_connection', (formData) => {
			const provEl = document.getElementById('seo_web_settings_ai_provider');
			const modelEl = document.getElementById('seo_web_settings_ai_model');
			const keyEl = document.getElementById('seo_web_settings_ai_key');
			if (provEl) formData.append('ai_provider', provEl.value);
			if (modelEl) formData.append('ai_model', modelEl.value.trim());
			if (keyEl) formData.append('ai_api_key', keyEl.value.trim());
		});

		const aiProviderEl = document.getElementById('seo_web_settings_ai_provider');
		const aiModelEl = document.getElementById('seo_web_settings_ai_model');
		if (aiProviderEl && aiModelEl) {
			aiProviderEl.addEventListener('change', () => {
				const cur = aiModelEl.value.trim();
				if (aiProviderEl.value === 'gemini' && (!cur || cur === 'gpt-4o-mini' || cur.toLowerCase().includes('gpt'))) {
					aiModelEl.value = 'gemini-3.5-flash-lite';
				} else if (aiProviderEl.value === 'openai' && (!cur || cur.toLowerCase().includes('gemini'))) {
					aiModelEl.value = 'gpt-4o-mini';
				}
			});
		}
	});
})();

(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		const app = document.getElementById('seo-web-analytics-app');
		if (!app) return;

		const config = window.seoWebAdmin || {};
		const i18n = config.i18n || {};
		const switcher = document.getElementById('seo-web-switcher');
		const dateSelect = document.getElementById('seo-web-date-range');
		const refreshBtn = document.getElementById('seo-web-refresh-btn');
		const alertsBox = document.getElementById('seo-web-analytics-alerts');
		const periodLabel = document.getElementById('seo-web-period-label');
		const cacheBadge = document.getElementById('seo-web-cache-badge');
		const querySearch = document.getElementById('seo-web-query-search');
		const oppTabs = Array.from(document.querySelectorAll('.seo-web-opp-tabs [data-opp-tab]'));

		let currentPayload = null;
		let activeOppTab = 'striking';
		let trendChart = null;

		const escapeHtml = (str) => {
			const div = document.createElement('div');
			div.textContent = str === null || str === undefined ? '' : String(str);
			return div.innerHTML;
		};

		const formatInt = (val) => Number(val || 0).toLocaleString();

		const formatDuration = (sec) => {
			const total = Math.max(0, Math.round(Number(sec) || 0));
			const mins = Math.floor(total / 60);
			const secs = total % 60;
			return `${mins}p ${String(secs).padStart(2, '0')}s`;
		};

		const renderDelta = (el, delta, opts) => {
			if (!el) return;
			el.classList.remove('seo-web-kpi-card__delta--up', 'seo-web-kpi-card__delta--down', 'seo-web-kpi-card__delta--flat');

			if (delta === null || delta === undefined || Number.isNaN(Number(delta))) {
				el.textContent = 'N/A';
				el.classList.add('seo-web-kpi-card__delta--flat');
				return;
			}

			const num = Number(delta);
			const suffix = (opts && opts.suffix) || '%';
			const invert = Boolean(opts && opts.invert);
			const sign = num > 0 ? '+' : '';
			el.textContent = `${sign}${num}${suffix}`;

			if (num === 0) {
				el.classList.add('seo-web-kpi-card__delta--flat');
			} else {
				const isGood = invert ? num < 0 : num > 0;
				el.classList.add(isGood ? 'seo-web-kpi-card__delta--up' : 'seo-web-kpi-card__delta--down');
			}
		};

		const renderPeriodHighlights = (payload) => {
			const bodyEl = document.getElementById('seo-web-highlights-body');
			const periodEl = document.getElementById('seo-web-highlights-period');
			if (!bodyEl) return;

			const hl = payload && payload.period_highlights ? payload.period_highlights : null;
			if (!hl) {
				const kw = (payload && payload.keyword_analytics) || {};
				const top3 = (kw.buckets && kw.buckets.top_1_3 && kw.buckets.top_1_3.count) || 0;
				const top10 = top3 + ((kw.buckets && kw.buckets.top_4_10 && kw.buckets.top_4_10.count) || 0);
				if (periodEl && payload && payload.period) {
					periodEl.textContent = `Kỳ ${payload.period.start} → ${payload.period.end} (Đang dùng cache cũ — bấm Làm mới để xem đối chiếu 2 kỳ đầy đủ)`;
				}
				bodyEl.innerHTML = `<p class="description">Hiện ghi nhận ${formatInt(top3)} từ khóa Top 1–3, ${formatInt(top10)} từ khóa Top 10 và ${formatInt((kw.movers_up || []).length)} từ khóa tăng hạng. Hãy bấm "Làm mới dữ liệu" để nạp đối chiếu 2 kỳ và tín hiệu GEO/AI mới nhất.</p>`;
				return;
			}

			if (periodEl) {
				const pStr = hl.period && hl.period.start ? `${hl.period.start} → ${hl.period.end}` : '—';
				const prevStr = hl.has_prev_gsc && hl.prev_period && hl.prev_period.start
					? ` so với kỳ trước (${hl.prev_period.start} → ${hl.prev_period.end})`
					: ' (Chưa đủ dữ liệu kỳ trước để đối chiếu)';
				periodEl.textContent = `Kỳ hiện tại: ${pStr}${prevStr}`;
			}

			const geo = hl.geo_ai || {};
			const geoHtml = !hl.has_ga4
				? '<span class="seo-web-ap-chip seo-web-ap-chip--warn">Chưa kết nối GA4</span>'
				: (!geo.available
					? '<span class="seo-web-ap-chip seo-web-ap-chip--warn">Chưa có dữ liệu AI Referral</span>'
					: `<strong>${formatInt(geo.curr_sessions)} sessions</strong> (kỳ trước: ${formatInt(geo.prev_sessions)})${Array.isArray(geo.top_sources) && geo.top_sources.length ? ` — ${geo.top_sources.map((s) => `${escapeHtml(s.source)}: ${formatInt(s.sessions)}`).join(', ')}` : ''}`);

			const tb = hl.top_buckets || {};
			const fmtDiff = (d) => (d === null || d === undefined ? '<span class="description">(Chưa có kỳ trước)</span>' : (d > 0 ? `<span class="seo-web-ap-chip seo-web-ap-chip--ok">+${d}</span>` : (d < 0 ? `<span class="seo-web-ap-chip seo-web-ap-chip--err">${d}</span>` : '<span>0</span>')));
			const gs = hl.growth_summary || {};
			const movers = Array.isArray(hl.top_movers) ? hl.top_movers : [];

			const moversHtml = movers.length
				? `<ul class="seo-web-ap-checklist" style="margin-top:8px;">
					${movers.map((m) => `<li><strong>${escapeHtml(m.label)}</strong>: vị trí ${Number(m.prev_position || 0).toFixed(1)} → ${Number(m.position || 0).toFixed(1)} (${m.pos_change > 0 ? '+' : ''}${Number(m.pos_change || 0).toFixed(1)} bậc), Clicks: ${formatInt(m.clicks)} (${m.clicks_change >= 0 ? '+' : ''}${formatInt(m.clicks_change)})${m.fixed_at ? ` <span class="seo-web-ap-chip seo-web-ap-chip--ok">Đã fix: ${escapeHtml(m.fixed_at)}</span>` : ''}</li>`).join('')}
				   </ul>`
				: '<p class="description" style="margin-top:8px;">Chưa có từ khóa hoặc URL nào tăng hạng nổi bật trong kỳ đối chiếu này.</p>';

			bodyEl.innerHTML = `
				<div class="seo-web-ap-impact-grid">
					<div class="seo-web-ap-impact-stat">
						<span>Tín hiệu GEO / AI Traffic (GA4)</span>
						<div>${geoHtml}</div>
					</div>
					<div class="seo-web-ap-impact-stat">
						<span>Nhóm Top 1–3</span>
						<strong>${formatInt(tb.top_1_3_curr)} từ khóa</strong>
						${fmtDiff(tb.top_1_3_diff)}
					</div>
					<div class="seo-web-ap-impact-stat">
						<span>Nhóm Top 10</span>
						<strong>${formatInt(tb.top_10_curr)} từ khóa</strong>
						${fmtDiff(tb.top_10_diff)}
					</div>
					<div class="seo-web-ap-impact-stat">
						<span>Nhóm đang tăng trưởng</span>
						<strong>${formatInt(gs.movers_up_count)} từ khóa tăng hạng &bull; ${formatInt(gs.growing_pages_count)} trang tăng traffic</strong>
					</div>
				</div>
				<div style="margin-top:10px;">
					<strong>Từ khóa / URL tăng trưởng nổi bật nhất trong kỳ:</strong>
					${moversHtml}
				</div>
				${hl.gsc_lag_note ? `<p class="description" style="margin-top:8px;">${escapeHtml(hl.gsc_lag_note)}</p>` : ''}
			`;
		};

		const renderKpis = (kpis) => {
			const gsc = (kpis && kpis.gsc) || {};
			const ga4 = (kpis && kpis.ga4) || {};

			const keText = ga4.has_conversions
				? `${formatInt(ga4.key_events)}${Number(ga4.revenue || 0) > 0 ? ' • ' + formatInt(ga4.revenue) : ''}`
				: 'Chưa cấu hình';

			const map = {
				clicks: { value: formatInt(gsc.clicks), delta: gsc.clicks_delta },
				impressions: { value: formatInt(gsc.impressions), delta: gsc.impressions_delta },
				ctr: { value: `${Number(gsc.ctr || 0).toFixed(2)}%`, delta: gsc.ctr_delta },
				position: { value: Number(gsc.position || 0).toFixed(1), delta: gsc.position_delta, suffix: '', invert: true },
				sessions: { value: formatInt(ga4.sessions), delta: ga4.sessions_delta },
				users: { value: formatInt(ga4.users), delta: ga4.users_delta },
				engagement_rate: { value: `${Number(ga4.engagement_rate || 0).toFixed(1)}%`, delta: ga4.engagement_rate_delta, suffix: 'pt' },
				key_events: { value: keText, delta: ga4.has_conversions ? ga4.key_events_delta : null },
			};

			Object.keys(map).forEach((key) => {
				const card = app.querySelector(`.seo-web-kpi-card[data-kpi="${key}"]`);
				if (!card) return;
				const valEl = card.querySelector('.seo-web-kpi-card__value');
				const deltaEl = card.querySelector('.seo-web-kpi-card__delta');
				if (valEl) valEl.textContent = map[key].value;
				renderDelta(deltaEl, map[key].delta, map[key]);
			});
		};

		const renderTrendChart = (trend) => {
			const canvas = document.getElementById('seo-web-trend-chart');
			if (!canvas || typeof window.Chart === 'undefined') return;

			const labels = (trend || []).map((row) => row.date);
			const clicks = (trend || []).map((row) => row.clicks);
			const sessions = (trend || []).map((row) => row.sessions);

			if (trendChart) {
				trendChart.destroy();
			}

			trendChart = new window.Chart(canvas.getContext('2d'), {
				type: 'line',
				data: {
					labels,
					datasets: [
						{
							label: i18n.gscClicks || 'Clicks (GSC)',
							data: clicks,
							borderColor: '#2271b1',
							backgroundColor: 'rgba(34, 113, 177, 0.12)',
							tension: 0.3,
							fill: true,
							pointRadius: 2,
						},
						{
							label: i18n.ga4Sessions || 'Organic Sessions (GA4)',
							data: sessions,
							borderColor: '#00a32a',
							backgroundColor: 'rgba(0, 163, 42, 0.08)',
							tension: 0.3,
							fill: false,
							pointRadius: 2,
						},
					],
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					interaction: { mode: 'index', intersect: false },
					scales: {
						y: { beginAtZero: true },
					},
				},
			});
		};

		const renderKeywordAnalytics = (kwData) => {
			const bucketsWrap = document.getElementById('seo-web-kw-buckets');
			const b = (kwData && kwData.buckets) || {};
			if (bucketsWrap) {
				const items = [
					{ key: 'top_1_3', label: 'Top 1–3' },
					{ key: 'top_4_10', label: 'Top 4–10' },
					{ key: 'top_11_20', label: 'Trang 2 (11–20)' },
					{ key: 'pos_21_plus', label: 'Vị trí 21+' },
				];
				bucketsWrap.innerHTML = items
					.map((it) => {
						const d = b[it.key] || { count: 0, clicks: 0, impressions: 0 };
						return `
							<article class="seo-web-kpi-card seo-web-card">
								<span class="seo-web-kpi-card__label">${escapeHtml(it.label)}</span>
								<div class="seo-web-kpi-card__value-row">
									<strong class="seo-web-kpi-card__value">${formatInt(d.count)} từ khóa</strong>
								</div>
								<span class="description">${formatInt(d.clicks)} Clicks • ${formatInt(d.impressions)} Impr</span>
							</article>
						`;
					})
					.join('');
			}

			const renderMovers = (selector, rows, isUp) => {
				const tb = document.querySelector(`${selector} tbody`);
				if (!tb) return;
				if (!rows || !rows.length) {
					tb.innerHTML = '<tr><td colspan="4">Chưa ghi nhận biến động đáng kể.</td></tr>';
					return;
				}
				tb.innerHTML = rows
					.map((r) => {
						const cls = isUp ? 'seo-web-ap-delta--up' : 'seo-web-ap-delta--down';
						const sign = Number(r.pos_change) > 0 ? '+' : '';
						return `
							<tr>
								<td><strong>${escapeHtml(r.query)}</strong></td>
								<td class="num">${Number(r.prev_position || 0).toFixed(1)} → ${Number(r.position || 0).toFixed(1)}</td>
								<td class="num"><span class="seo-web-ap-delta ${cls}">${sign}${Number(r.pos_change || 0).toFixed(1)} bậc</span></td>
								<td class="num">${formatInt(r.clicks)} (${r.clicks_change >= 0 ? '+' : ''}${formatInt(r.clicks_change)})</td>
							</tr>
						`;
					})
					.join('');
			};

			renderMovers('#seo-web-kw-up-table', kwData && kwData.movers_up, true);
			renderMovers('#seo-web-kw-down-table', kwData && kwData.movers_down, false);
		};

		const renderQueriesTable = () => {
			const table = document.getElementById('seo-web-queries-table');
			const tbody = table ? table.querySelector('tbody') : null;
			const thead = table ? table.querySelector('thead') : null;
			if (!tbody || !currentPayload) return;

			const isQueryPage = activeOppTab === 'query-page';
			if (thead) {
				thead.innerHTML = isQueryPage
					? '<tr><th>Từ khóa (Query)</th><th>Trang đích (Page)</th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">CTR</th><th class="num">Vị trí TB</th></tr>'
					: '<tr><th>Từ khóa (Query)</th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">CTR</th><th class="num">Vị trí TB</th></tr>';
			}

			let rows = [];
			if (activeOppTab === 'striking') {
				rows = currentPayload.striking_distance || [];
			} else if (activeOppTab === 'low-ctr') {
				rows = currentPayload.low_ctr || [];
			} else if (isQueryPage) {
				rows = currentPayload.query_pages || [];
			} else {
				rows = currentPayload.top_queries || [];
			}

			const filterText = querySearch ? querySearch.value.trim().toLowerCase() : '';
			if (filterText) {
				rows = rows.filter((r) =>
					(r.query || '').toLowerCase().includes(filterText)
					|| (r.page || '').toLowerCase().includes(filterText)
				);
			}

			const colCount = isQueryPage ? 6 : 5;
			if (!rows.length) {
				tbody.innerHTML = `<tr><td colspan="${colCount}">${escapeHtml(i18n.noKeywords || 'Không tìm thấy từ khóa phù hợp trong chế độ xem này.')}</td></tr>`;
				return;
			}

			tbody.innerHTML = rows.map((r) => `
				<tr>
					<td><strong>${escapeHtml(r.query)}</strong></td>
					${isQueryPage ? `<td class="seo-web-url-cell"><a href="${escapeHtml(r.page || '#')}" target="_blank" rel="noopener noreferrer">${escapeHtml(r.page || '—')}</a></td>` : ''}
					<td class="num">${formatInt(r.clicks)}</td>
					<td class="num">${formatInt(r.impressions)}</td>
					<td class="num">${Number(r.ctr || 0).toFixed(2)}%</td>
					<td class="num">${Number(r.position || 0).toFixed(1)}</td>
				</tr>
			`).join('');
		};

		const pageSearchInput = document.getElementById('seo-web-page-search');
		const pageSortSelect = document.getElementById('seo-web-page-sort');

		const renderLandingPages = (pages) => {
			const tbody = document.querySelector('#seo-web-pages-table tbody');
			if (!tbody) return;

			let list = Array.isArray(pages) ? pages.slice() : [];
			const q = pageSearchInput ? pageSearchInput.value.trim().toLowerCase() : '';
			if (q) {
				list = list.filter((p) => (p.page || '').toLowerCase().includes(q) || (p.full_url || '').toLowerCase().includes(q));
			}

			const sortBy = pageSortSelect ? pageSortSelect.value : 'clicks';
			list.sort((a, b) => Number(b[sortBy] || 0) - Number(a[sortBy] || 0));

			if (!list.length) {
				tbody.innerHTML = `<tr><td colspan="9">${escapeHtml(i18n.noLandingPages || 'Chưa có dữ liệu trang đích trong khoảng thời gian này.')}</td></tr>`;
				return;
			}

			tbody.innerHTML = list.map((p) => {
				const isLowEng = p.clicks > 0 && p.sessions > 0 && Number(p.engagement_rate) < 40;
				const rowClass = isLowEng ? 'seo-web-row--warn' : '';
				const warnPill = isLowEng ? `<span class="seo-web-warn-pill">${escapeHtml(i18n.lowEngagement || 'Tương tác thấp')}</span>` : '';

				return `
					<tr class="${rowClass}">
						<td class="seo-web-url-cell">${escapeHtml(p.page)}${warnPill}</td>
						<td class="num">${formatInt(p.clicks)}</td>
						<td class="num">${formatInt(p.impressions)}</td>
						<td class="num">${Number(p.ctr || 0).toFixed(2)}%</td>
						<td class="num">${Number(p.position || 0).toFixed(1)}</td>
						<td class="num">${formatInt(p.sessions)}</td>
						<td class="num">${formatInt(p.users || 0)}</td>
						<td class="num">${Number(p.engagement_rate || 0).toFixed(1)}%</td>
						<td class="num">${formatInt(p.key_events || 0)}</td>
					</tr>
				`;
			}).join('');
		};

		if (pageSearchInput) pageSearchInput.addEventListener('input', () => currentPayload && renderLandingPages(currentPayload.landing_pages));
		if (pageSortSelect) pageSortSelect.addEventListener('change', () => currentPayload && renderLandingPages(currentPayload.landing_pages));

		const renderSimpleTable = (selector, rows, labelKey) => {
			const tbody = document.querySelector(`${selector} tbody`);
			if (!tbody) return;

			if (!rows || !rows.length) {
				tbody.innerHTML = `<tr><td colspan="5">${escapeHtml(i18n.noData || 'Chưa có dữ liệu.')}</td></tr>`;
				return;
			}

			tbody.innerHTML = rows.map((r) => `
				<tr>
					<td><strong>${escapeHtml(r[labelKey])}</strong></td>
					<td class="num">${formatInt(r.clicks)}</td>
					<td class="num">${formatInt(r.impressions)}</td>
					<td class="num">${Number(r.ctr || 0).toFixed(2)}%</td>
					<td class="num">${Number(r.position || 0).toFixed(1)}</td>
				</tr>
			`).join('');
		};

		const renderAlerts = (errors) => {
			if (!alertsBox) return;
			const messages = Object.values(errors || {}).filter(Boolean);
			if (!messages.length) {
				alertsBox.innerHTML = '';
				alertsBox.hidden = true;
				return;
			}

			alertsBox.innerHTML = messages.map((msg) => `
				<div class="seo-web-notice seo-web-notice--error" role="alert">${escapeHtml(msg)}</div>
			`).join('');
			alertsBox.hidden = false;
		};

		const renderConversions = (conv) => {
			const wrap = document.getElementById('seo-web-conversions-content');
			if (!wrap) return;
			const c = conv || {};
			const statusBanner = !c.has_tracking
				? `<div class="seo-web-notice" style="margin-bottom:16px;">GA4 Property hiện tại chưa ghi nhận Key Events (Leads/Booking) hoặc Doanh thu cho kênh Organic Search. Hãy đánh dấu Key Events trong GA4 Admin → Events.</div>`
				: '';

			const funnelHtml = Array.isArray(c.funnel)
				? `<div class="seo-web-funnel-grid">${c.funnel.map((st, idx) => `
					<div class="seo-web-funnel-step">
						<span class="seo-web-funnel-step__num">Bước ${idx + 1}</span>
						<strong>${escapeHtml(st.step)}</strong>
						<span class="seo-web-funnel-step__val">${formatInt(st.value)}</span>
					</div>
				`).join('')}</div>`
				: '';

			const evRows = Array.isArray(c.events) && c.events.length
				? c.events.map((ev) => `
					<tr>
						<td><code>${escapeHtml(ev.event_name)}</code></td>
						<td class="num">${formatInt(ev.event_count)}</td>
						<td class="num">${formatInt(ev.key_events)}</td>
						<td class="num">${formatInt(ev.revenue)}</td>
					</tr>
				`).join('')
				: '<tr><td colspan="4">Chưa có sự kiện nào được ghi nhận từ Organic Search.</td></tr>';

			wrap.innerHTML = `
				${statusBanner}
				<section class="seo-web-kpi-grid seo-web-kpi-grid--4" style="margin-bottom:20px;">
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Leads / Key Events</span><strong class="seo-web-kpi-card__value">${formatInt(c.leads_count || c.key_events || 0)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Booking / Purchase</span><strong class="seo-web-kpi-card__value">${formatInt(c.booking_count || 0)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Tỷ lệ chuyển đổi (CR)</span><strong class="seo-web-kpi-card__value">${Number(c.conversion_rate || 0).toFixed(2)}%</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Doanh thu (GA4)</span><strong class="seo-web-kpi-card__value">${formatInt(c.revenue || 0)}</strong></article>
				</section>
				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header"><h3>Phễu chuyển đổi Organic Search (Funnel)</h3></div>
					<div class="seo-web-card__body">${funnelHtml}</div>
				</section>
				<section class="seo-web-card">
					<div class="seo-web-card__header"><h3>Chi tiết sự kiện GA4 (Organic Search)</h3></div>
					<div class="seo-web-card__body"><div class="seo-web-table-wrap">
						<table class="widefat striped seo-web-data-table">
							<thead><tr><th>Tên sự kiện (Event)</th><th class="num">Số lần</th><th class="num">Key Events</th><th class="num">Doanh thu</th></tr></thead>
							<tbody>${evRows}</tbody>
						</table>
					</div></div>
				</section>
			`;
		};

		const renderTechnicalSeo = (tech) => {
			const wrap = document.getElementById('seo-web-technical-content');
			if (!wrap) return;
			const crawl = (tech && tech.crawl) || {};
			const s = crawl.summary || {};
			const pages = Array.isArray(crawl.pages) ? crawl.pages : [];

			const rowsHtml = pages.length
				? pages.map((p) => {
					const code = Number(p.status_code || 0);
					const codeCls = code >= 200 && code < 300 ? 'ok' : (code >= 300 && code < 400 ? 'warn' : 'err');
					const redirText = p.is_redirect ? `Có → ${escapeHtml(p.redirect_to || '')}` : 'Không';
					const canonText = p.canonical_status === 'match' ? 'Khớp URL' : (p.canonical_status === 'mismatch' ? `Khác (${escapeHtml(p.canonical)})` : 'Thiếu');
					const brokenCnt = Array.isArray(p.broken_links) ? p.broken_links.length : 0;

					return `
						<tr>
							<td class="seo-web-url-cell"><a href="${escapeHtml(p.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(p.url)}</a></td>
							<td class="num"><span class="seo-web-ap-chip seo-web-ap-chip--${codeCls}">${code || 'Lỗi'}</span></td>
							<td>${redirText}</td>
							<td>${canonText}</td>
							<td>${p.fetched ? `${escapeHtml(p.title || '(Trống)')} (${escapeHtml(p.title_len || 0)} ký tự)` : escapeHtml(p.error || 'Lỗi')}</td>
							<td class="num">${p.fetched ? escapeHtml(p.h1_count || 0) : '—'}</td>
							<td class="num">${brokenCnt > 0 ? `<span class="seo-web-ap-chip seo-web-ap-chip--err">${brokenCnt} link lỗi</span>` : '<span class="seo-web-ap-chip seo-web-ap-chip--ok">0</span>'}</td>
						</tr>
					`;
				}).join('')
				: '<tr><td colspan="7">Chưa có dữ liệu crawl trang web.</td></tr>';

			wrap.innerHTML = `
				<section class="seo-web-kpi-grid seo-web-kpi-grid--4" style="margin-bottom:18px;">
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Trang đã quét</span><strong class="seo-web-kpi-card__value">${formatInt(s.crawled_count || 0)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">HTTP 200 OK / Redirect</span><strong class="seo-web-kpi-card__value">${formatInt(s.ok_2xx || 0)} / ${formatInt(s.redirects || 0)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Thiếu Canonical / Thiếu H1</span><strong class="seo-web-kpi-card__value">${formatInt(s.missing_canon || 0)} / ${formatInt(s.missing_h1 || 0)}</strong></article>
					<article class="seo-web-kpi-card seo-web-card"><span class="seo-web-kpi-card__label">Broken Links phát hiện</span><strong class="seo-web-kpi-card__value">${formatInt(s.broken_links || 0)}</strong></article>
				</section>
				<div class="seo-web-table-wrap" style="margin-bottom:16px;">
					<table class="widefat striped seo-web-data-table">
						<thead><tr><th>URL</th><th class="num">Status</th><th>Redirect</th><th>Canonical</th><th>Title</th><th class="num">H1</th><th class="num">Broken Links</th></tr></thead>
						<tbody>${rowsHtml}</tbody>
					</table>
				</div>
				<div class="seo-web-info-banner" style="margin-bottom:0;">
					<strong>Indexing &amp; Core Web Vitals (GSC + GA4):</strong> Search Analytics API hiện không trả trực tiếp báo cáo Core Web Vitals hay Indexing Coverage; hãy kết hợp đối chiếu trên Google Search Console (Page Indexing &amp; Core Web Vitals) cùng bảng hiệu suất thiết bị Mobile/Desktop ở Tab 01.
				</div>
			`;
		};

		const renderContentIntelligence = (ci, declining) => {
			const wrap = document.getElementById('seo-web-content-intelligence');
			if (!wrap) return;
			const data = ci || {};
			const cannib = Array.isArray(data.cannibalization) ? data.cannibalization : [];
			const lowConv = Array.isArray(data.low_conv_pages) ? data.low_conv_pages : [];
			const audit = Array.isArray(data.content_audit) ? data.content_audit : [];
			const drops = Array.isArray(declining) ? declining : [];

			const cannibHtml = cannib.length
				? cannib.map((c) => `
					<tr>
						<td><strong>${escapeHtml(c.query)}</strong></td>
						<td class="num">${formatInt(c.url_count)} URL</td>
						<td class="num">${formatInt(c.total_impressions)}</td>
						<td>${(c.urls || []).map((u) => `<div><code>Pos ${u.position}</code> • ${escapeHtml(u.url)} (${formatInt(u.impressions)} impr)</div>`).join('')}</td>
					</tr>
				`).join('')
				: '<tr><td colspan="4">Không phát hiện Keyword Cannibalization đáng kể trong nhóm từ khóa hiện tại.</td></tr>';

			const auditHtml = audit.length
				? audit.map((a) => `
					<tr>
						<td class="seo-web-url-cell"><a href="${escapeHtml(a.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(a.url)}</a></td>
						<td class="num">${formatInt(a.word_count)} từ</td>
						<td class="num">${formatInt(a.h2_count)} H2 / ${formatInt(a.h3_count)} H3</td>
						<td>${(a.h2_list || []).length ? a.h2_list.map((h) => `<span class="seo-web-ap-chip seo-web-ap-chip--ok" style="margin:2px;">${escapeHtml(h)}</span>`).join(' ') : '<em>Chưa có H2</em>'}</td>
						<td>${(a.gaps || []).length ? a.gaps.map((g) => `<div class="seo-web-ap-drop-val">• ${escapeHtml(g)}</div>`).join('') : '<span class="seo-web-ap-chip seo-web-ap-chip--ok">Cấu trúc tốt</span>'}</td>
					</tr>
				`).join('')
				: '<tr><td colspan="5">Chưa có dữ liệu crawl nội dung.</td></tr>';

			const dropHtml = drops.length
				? drops.slice(0, 10).map((d) => `<tr><td class="seo-web-url-cell">${escapeHtml(d.url || d.path)}</td><td class="num">${formatInt(d.prev_clicks)} → ${formatInt(d.clicks)}</td><td class="num"><span class="seo-web-ap-drop-val">${escapeHtml(d.clicks_diff)} (${escapeHtml(d.clicks_pct)}%)</span></td></tr>`).join('')
				: '<tr><td colspan="3">Không có URL giảm traffic mạnh so với kỳ trước.</td></tr>';

			const lowConvHtml = lowConv.length
				? lowConv.slice(0, 10).map((p) => `<tr><td class="seo-web-url-cell">${escapeHtml(p.page)}</td><td class="num">${formatInt(p.sessions)}</td><td class="num">${Number(p.engagement_rate || 0).toFixed(1)}%</td><td class="num">${formatInt(p.key_events || 0)}</td></tr>`).join('')
				: '<tr><td colspan="4">Chưa phát hiện trang traffic cao nhưng tương tác/chuyển đổi thấp.</td></tr>';

			wrap.innerHTML = `
				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header"><h3>Phát hiện Keyword Cannibalization (Nhiều URL cùng cạnh tranh 1 từ khóa)</h3></div>
					<div class="seo-web-card__body"><div class="seo-web-table-wrap">
						<table class="widefat striped seo-web-data-table">
							<thead><tr><th>Từ khóa</th><th class="num">Số URL</th><th class="num">Tổng Impressions</th><th>Các URL đang cạnh tranh</th></tr></thead>
							<tbody>${cannibHtml}</tbody>
						</table>
					</div></div>
				</section>
				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header"><h3>Kiểm tra cấu trúc nội dung thực tế (H2/H3, Độ dài &amp; Content Gap)</h3></div>
					<div class="seo-web-card__body"><div class="seo-web-table-wrap">
						<table class="widefat striped seo-web-data-table">
							<thead><tr><th>URL</th><th class="num">Độ dài</th><th class="num">Headings</th><th>Các mục H2 hiện có</th><th>Gợi ý Content Gap</th></tr></thead>
							<tbody>${auditHtml}</tbody>
						</table>
					</div></div>
				</section>
				<section class="seo-web-breakdown-grid">
					<div class="seo-web-card">
						<div class="seo-web-card__header"><h3>URL giảm traffic so với kỳ trước</h3></div>
						<div class="seo-web-card__body"><table class="widefat striped seo-web-data-table"><thead><tr><th>URL</th><th class="num">Clicks</th><th class="num">Giảm</th></tr></thead><tbody>${dropHtml}</tbody></table></div>
					</div>
					<div class="seo-web-card">
						<div class="seo-web-card__header"><h3>Trang traffic cao nhưng Engagement/Conversion thấp</h3></div>
						<div class="seo-web-card__body"><table class="widefat striped seo-web-data-table"><thead><tr><th>URL</th><th class="num">Sessions</th><th class="num">Engagement</th><th class="num">Key Events</th></tr></thead><tbody>${lowConvHtml}</tbody></table></div>
					</div>
				</section>
			`;
		};

		let currentReportText = '';
		const renderSeoReports = (payload, modeDays) => {
			const wrap = document.getElementById('seo-web-reports-content');
			if (!wrap || !payload) return;
			const gsc = (payload.kpis && payload.kpis.gsc) || {};
			const ga4 = (payload.kpis && payload.kpis.ga4) || {};
			const conv = payload.conversions || {};
			const kw = payload.keyword_analytics || {};
			const apSum = (payload.action_plan && payload.action_plan.summary) || {};
			const label = Number(modeDays) === 7 ? 'Báo cáo Tuần (7 ngày)' : 'Báo cáo Tháng (28 ngày)';
			const topPages = (payload.landing_pages || []).slice(0, 5);
			const gainers = (kw.movers_up || []).slice(0, 5);

			currentReportText = [
				`=== ${label} (${payload.period ? payload.period.start + ' → ' + payload.period.end : ''}) ===`,
				`1. Traffic Growth: GSC Clicks ${gsc.clicks || 0} (${gsc.clicks_delta ?? 'N/A'}%), Impressions ${gsc.impressions || 0}, GA4 Organic Sessions ${ga4.sessions || 0} (${ga4.sessions_delta ?? 'N/A'}%), Engagement Rate ${ga4.engagement_rate || 0}%.`,
				`2. Keyword Movement: Top 1–3: ${(kw.buckets && kw.buckets.top_1_3 && kw.buckets.top_1_3.count) || 0}, Top 4–10: ${(kw.buckets && kw.buckets.top_4_10 && kw.buckets.top_4_10.count) || 0}, Trang 2 (11–20): ${(kw.buckets && kw.buckets.top_11_20 && kw.buckets.top_11_20.count) || 0}. Từ khóa tăng hạng: ${(kw.movers_up || []).length}, giảm hạng: ${(kw.movers_down || []).length}.`,
				`3. Landing Page Performance (Top 5): ${topPages.map((p) => `${p.page} (${p.clicks} clicks, ${p.sessions} sessions)`).join('; ') || 'Chưa có'}.`,
				`4. Conversion Performance: Key Events/Leads: ${conv.key_events || 0}, Booking: ${conv.booking_count || 0}, CR: ${conv.conversion_rate || 0}%, Doanh thu: ${conv.revenue || 0}.`,
				`5. Action Plan Progress (Issue 01 – Issue 04): Tổng ${apSum.total || 0} | Chưa làm: ${apSum.pending || 0} | Đang làm: ${apSum.in_progress || 0} | Đã hoàn tất: ${apSum.completed || 0}.`,
			].join('\n');

			wrap.innerHTML = `
				<div class="seo-web-report-grid">
					<div class="seo-web-report-card"><h4>1. Tăng trưởng Traffic</h4><p>Clicks (GSC): <strong>${formatInt(gsc.clicks)}</strong> (${gsc.clicks_delta ?? 'N/A'}%) &bull; Organic Sessions (GA4): <strong>${formatInt(ga4.sessions)}</strong> (${ga4.sessions_delta ?? 'N/A'}%) &bull; Engagement: <strong>${Number(ga4.engagement_rate || 0).toFixed(1)}%</strong></p></div>
					<div class="seo-web-report-card"><h4>2. Biến động Từ khóa</h4><p>Top 1–3: <strong>${formatInt(kw.buckets && kw.buckets.top_1_3 && kw.buckets.top_1_3.count)}</strong> &bull; Top 4–10: <strong>${formatInt(kw.buckets && kw.buckets.top_4_10 && kw.buckets.top_4_10.count)}</strong> &bull; Trang 2: <strong>${formatInt(kw.buckets && kw.buckets.top_11_20 && kw.buckets.top_11_20.count)}</strong></p>${gainers.length ? `<p class="description">Tăng nổi bật: ${gainers.map((g) => `<code>${escapeHtml(g.query)} (+${g.pos_change})</code>`).join(', ')}</p>` : ''}</div>
					<div class="seo-web-report-card"><h4>3. Hiệu suất Trang đích</h4><p>${topPages.length ? topPages.map((p) => `<div>• <strong>${escapeHtml(p.page)}</strong>: ${formatInt(p.clicks)} clicks, ${formatInt(p.sessions)} sessions</div>`).join('') : 'Chưa có dữ liệu.'}</p></div>
					<div class="seo-web-report-card"><h4>4. Hiệu suất Chuyển đổi</h4><p>Key Events: <strong>${formatInt(conv.key_events || 0)}</strong> &bull; Booking: <strong>${formatInt(conv.booking_count || 0)}</strong> &bull; CR: <strong>${Number(conv.conversion_rate || 0).toFixed(2)}%</strong> &bull; Doanh thu: <strong>${formatInt(conv.revenue || 0)}</strong></p></div>
					<div class="seo-web-report-card"><h4>5. Tiến độ Action Plan (Issue 01 – Issue 04)</h4><p>Tổng: <strong>${formatInt(apSum.total || 0)}</strong> &bull; Chưa làm: <strong>${formatInt(apSum.pending || 0)}</strong> &bull; Đang làm: <strong>${formatInt(apSum.in_progress || 0)}</strong> &bull; Đã hoàn tất: <strong>${formatInt(apSum.completed || 0)}</strong></p></div>
				</div>
			`;
		};

		// =====================================================================
		// Module 09: Growth Roadmap (Lộ trình phát triển web 30-60-90 ngày)
		// =====================================================================
		let roadmapData = null;
		const roadmapFilter = document.getElementById('seo-web-roadmap-phase-filter');
		const roadmapCopyBtn = document.getElementById('seo-web-copy-roadmap-btn');
		const roadmapOverview = document.getElementById('seo-web-roadmap-overview');
		const roadmapPhasesWrap = document.getElementById('seo-web-roadmap-phases');

		const buildRoadmapSummaryText = (rm) => {
			if (!rm) return '';
			const s = rm.summary || {};
			const phases = rm.phases || {};
			const items = Array.isArray(rm.items) ? rm.items : [];
			const lines = [
				`LỘ TRÌNH PHÁT TRIỂN WEB (GROWTH ROADMAP): ${rm.site_name || ''}`,
				`Khoảng thời gian dữ liệu: ${rm.period_label || ''}`,
				`Tình trạng hiện tại: ${rm.condition_summary || ''}`,
				`Tiến độ tổng thể: ${s.completed || 0}/${s.total || 0} hoàn tất (Chưa làm: ${s.pending || 0}, Đang làm: ${s.in_progress || 0}, Cần thêm dữ liệu: ${s.needs_data || 0})`,
			];
			if (Array.isArray(rm.missing_data) && rm.missing_data.length) {
				lines.push('\nDữ liệu còn thiếu / cần lưu ý:');
				rm.missing_data.forEach((m) => lines.push(`  - ${m}`));
			}
			['30d', '60d', '90d'].forEach((pKey) => {
				const pItems = items.filter((it) => it.phase === pKey);
				lines.push(`\n=== ${phases[pKey] || pKey} (${pItems.length} đầu việc) ===`);
				if (!pItems.length) {
					lines.push('  (Không có đầu việc phát sinh theo dữ liệu hiện tại)');
				}
				pItems.forEach((it, idx) => {
					const k = it.kpi || {};
					lines.push(`  ${idx + 1}. [${String(it.priority || '').toUpperCase()} | ${it.status}] ${it.title}`);
					lines.push(`     - Căn cứ (${it.evidence_type}): ${it.problem_or_opportunity}`);
					if (Array.isArray(it.related_targets) && it.related_targets.length) {
						lines.push(`     - Liên quan: ${it.related_targets.join('; ')}`);
					}
					if (it.action_plan_ref) lines.push(`     - Action Plan: ${it.action_plan_ref}`);
					lines.push(`     - KPI (${k.group || ''}): ${k.metric || ''} | Baseline: ${k.baseline || ''} (${k.baseline_period || ''}) | Mục tiêu: ${k.target || ''}`);
					if (it.user_note) lines.push(`     - Ghi chú: ${it.user_note}`);
				});
			});
			return lines.join('\n');
		};

		const renderGrowthRoadmap = (rm) => {
			roadmapData = rm && typeof rm === 'object' ? rm : null;
			if (!roadmapOverview || !roadmapPhasesWrap) return;

			if (!roadmapData || !Array.isArray(roadmapData.items)) {
				roadmapOverview.innerHTML = '<p>Chưa có dữ liệu lộ trình phát triển.</p>';
				roadmapPhasesWrap.innerHTML = '';
				return;
			}

			const s = roadmapData.summary || {};
			const donePct = s.total > 0 ? Math.round(((s.completed || 0) / s.total) * 100) : 0;
			const missingHtml = Array.isArray(roadmapData.missing_data) && roadmapData.missing_data.length
				? `<div class="seo-web-info-banner" style="margin:12px 0 0;"><strong>Dữ liệu còn thiếu:</strong> ${roadmapData.missing_data.map((m) => escapeHtml(m)).join(' • ')}</div>`
				: '';

			roadmapOverview.innerHTML = `
				<div class="seo-web-ap-summary" style="margin-bottom:10px;">
					<span class="seo-web-ap-pill">Thời gian dữ liệu: ${escapeHtml(roadmapData.period_label || '')}</span>
					<span class="seo-web-ap-pill">Tổng đầu việc: ${formatInt(s.total || 0)}</span>
					<span class="seo-web-ap-pill seo-web-ap-pill--high">Ưu tiên Cao: ${formatInt(s.high || 0)}</span>
					<span class="seo-web-ap-pill">Trung bình: ${formatInt(s.medium || 0)} | Thấp: ${formatInt(s.low || 0)}</span>
					<span class="seo-web-ap-pill seo-web-ap-pill--done">Hoàn thành: ${formatInt(s.completed || 0)}/${formatInt(s.total || 0)} (${donePct}%)</span>
				</div>
				<p class="description" style="margin:0;"><strong>Nhận định tổng quan:</strong> ${escapeHtml(roadmapData.condition_summary || '')}</p>
				${missingHtml}
			`;

			const phaseFilterVal = roadmapFilter ? roadmapFilter.value : 'all';
			const phaseKeys = phaseFilterVal === 'all' ? ['30d', '60d', '90d'] : [phaseFilterVal];
			const phasesMap = roadmapData.phases || {};

			const statusOptions = [
				{ value: 'pending', label: 'Chưa làm' },
				{ value: 'in_progress', label: 'Đang làm' },
				{ value: 'completed', label: 'Đã hoàn tất' },
				{ value: 'needs_data', label: 'Cần thêm dữ liệu' },
			];
			const priorityOptions = [
				{ value: 'high', label: 'Cao' },
				{ value: 'medium', label: 'Trung bình' },
				{ value: 'low', label: 'Thấp' },
			];

			roadmapPhasesWrap.innerHTML = phaseKeys
				.map((pKey) => {
					const phaseItems = roadmapData.items.filter((it) => it.phase === pKey);
					const itemsHtml = phaseItems.length
						? phaseItems
								.map((it) => {
									const k = it.kpi || {};
									const statusOptsHtml = statusOptions
										.map((o) => `<option value="${o.value}" ${it.status === o.value ? 'selected' : ''}>${escapeHtml(o.label)}</option>`)
										.join('');
									const prioOptsHtml = priorityOptions
										.map((o) => `<option value="${o.value}" ${it.priority === o.value ? 'selected' : ''}>${escapeHtml(o.label)}</option>`)
										.join('');
									const targetsHtml = Array.isArray(it.related_targets) && it.related_targets.length
										? `<div class="seo-web-rm-targets"><strong>URL / Query liên quan:</strong> ${it.related_targets.map((t) => `<code>${escapeHtml(t)}</code>`).join(' ')}</div>`
										: '';
									const stepsHtml = Array.isArray(it.steps) && it.steps.length
										? `<ol class="seo-web-rm-steps">${it.steps.map((st) => `<li>${escapeHtml(st)}</li>`).join('')}</ol>`
										: '';
									const savedNote = it.user_note
										? `<div class="seo-web-ap-saved-note"><strong>Ghi chú:</strong> ${escapeHtml(it.user_note)}</div>`
										: '';

									return `
										<article class="seo-web-card seo-web-ap-card seo-web-ap-card--${escapeHtml(it.priority)} seo-web-ap-card--${escapeHtml(it.status)}" data-rm-id="${escapeHtml(it.id)}">
											<div class="seo-web-card__body">
												<div class="seo-web-ap-card__top">
													<div class="seo-web-ap-card__badges">
														<span class="seo-web-ap-badge seo-web-ap-badge--rule">${escapeHtml(it.evidence_type || '')}</span>
														${it.action_plan_ref ? `<span class="seo-web-ap-badge seo-web-ap-badge--priority-medium">Liên kết: ${escapeHtml(it.action_plan_ref)}</span>` : ''}
													</div>
													<div class="seo-web-ap-card__controls">
														<select class="seo-web-rm-priority-select" data-rm-id="${escapeHtml(it.id)}" aria-label="Mức ưu tiên">${prioOptsHtml}</select>
														<select class="seo-web-rm-status-select" data-rm-id="${escapeHtml(it.id)}" aria-label="Trạng thái lộ trình">${statusOptsHtml}</select>
													</div>
												</div>
												<h4 class="seo-web-ap-card__title">${escapeHtml(it.title)}</h4>
												<p class="seo-web-ap-diagnosis">${escapeHtml(it.problem_or_opportunity)}</p>
												<p class="description" style="margin:0 0 8px;"><strong>Căn cứ:</strong> ${escapeHtml(it.evidence || '')} &bull; <strong>Mục tiêu:</strong> ${escapeHtml(it.goal || '')}</p>
												${targetsHtml}
												${stepsHtml}
												<div class="seo-web-rm-kpi-bar">
													<span><strong>KPI (${escapeHtml(k.group || '')}):</strong> ${escapeHtml(k.metric || '')}</span>
													<span><strong>Baseline (${escapeHtml(k.baseline_period || '')}):</strong> ${escapeHtml(k.baseline || '')}</span>
													<span><strong>Mục tiêu:</strong> ${escapeHtml(k.target || '')} (${escapeHtml(k.eval_window || '')})</span>
													<span><strong>Nguồn:</strong> ${escapeHtml(k.source || '')}</span>
												</div>
												<div class="seo-web-ap-footer">
													${savedNote}
													<div class="seo-web-ap-note-row">
														<input type="text" class="regular-text seo-web-ap-note-input seo-web-rm-note-input" data-rm-id="${escapeHtml(it.id)}" placeholder="Thêm ghi chú cho hạng mục lộ trình này..." />
														<button type="button" class="button seo-web-rm-save-note-btn" data-rm-id="${escapeHtml(it.id)}">Lưu ghi chú</button>
													</div>
												</div>
											</div>
										</article>
									`;
								})
								.join('')
						: '<div class="seo-web-card"><div class="seo-web-card__body"><p>Không có đầu việc phát sinh cho giai đoạn này theo dữ liệu hiện tại.</p></div></div>';

					return `
						<section class="seo-web-rm-phase-block">
							<h3 class="seo-web-rm-phase-title">${escapeHtml(phasesMap[pKey] || pKey)} (${phaseItems.length})</h3>
							<div class="seo-web-action-plan-list">${itemsHtml}</div>
						</section>
					`;
				})
				.join('');
		};

		if (roadmapFilter) {
			roadmapFilter.addEventListener('change', () => renderGrowthRoadmap(roadmapData));
		}
		if (roadmapCopyBtn) {
			roadmapCopyBtn.addEventListener('click', () => {
				const txt = buildRoadmapSummaryText(roadmapData);
				if (txt && navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(txt).then(() => {
						const orig = roadmapCopyBtn.textContent;
						roadmapCopyBtn.textContent = i18n.copied || 'Đã sao chép!';
						setTimeout(() => { roadmapCopyBtn.textContent = orig; }, 1500);
					});
				}
			});
		}
		if (roadmapPhasesWrap) {
			const updateRoadmapItem = (itemId, payload) => {
				const fd = new FormData();
				fd.append('action', 'seo_web_roadmap_update_item');
				fd.append('nonce', config.nonce || '');
				fd.append('item_id', itemId);
				if (payload.status !== undefined) fd.append('status', payload.status);
				if (payload.priority !== undefined) fd.append('priority', payload.priority);
				if (payload.note !== undefined) fd.append('note', payload.note);

				return fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.item && roadmapData && Array.isArray(roadmapData.items)) {
							const idx = roadmapData.items.findIndex((i) => String(i.id) === String(itemId));
							if (idx !== -1) {
								roadmapData.items[idx] = Object.assign({}, roadmapData.items[idx], res.data.item);
							}
							const s = { total: roadmapData.items.length, high: 0, medium: 0, low: 0, pending: 0, in_progress: 0, completed: 0, needs_data: 0 };
							roadmapData.items.forEach((i) => {
								if (s[i.priority] !== undefined) s[i.priority]++;
								if (s[i.status] !== undefined) s[i.status]++;
							});
							roadmapData.summary = s;
							renderGrowthRoadmap(roadmapData);
						}
					});
			};

			roadmapPhasesWrap.addEventListener('change', (e) => {
				const stSel = e.target.closest('.seo-web-rm-status-select');
				if (stSel) {
					stSel.disabled = true;
					updateRoadmapItem(stSel.getAttribute('data-rm-id'), { status: stSel.value }).finally(() => { stSel.disabled = false; });
					return;
				}
				const prSel = e.target.closest('.seo-web-rm-priority-select');
				if (prSel) {
					prSel.disabled = true;
					updateRoadmapItem(prSel.getAttribute('data-rm-id'), { priority: prSel.value }).finally(() => { prSel.disabled = false; });
				}
			});

			roadmapPhasesWrap.addEventListener('click', (e) => {
				const noteBtn = e.target.closest('.seo-web-rm-save-note-btn');
				if (!noteBtn) return;
				const itemId = noteBtn.getAttribute('data-rm-id');
				const input = roadmapPhasesWrap.querySelector(`.seo-web-rm-note-input[data-rm-id="${itemId}"]`);
				const note = input ? input.value.trim() : '';
				noteBtn.disabled = true;
				updateRoadmapItem(itemId, { note }).finally(() => { noteBtn.disabled = false; });
			});
		}

		const clearLoadingStates = (errorMessage) => {
			const fallbackMsg = escapeHtml(errorMessage || i18n.noData || 'Chưa có dữ liệu.');
			if (periodLabel && periodLabel.textContent.indexOf('Đang tải') !== -1) {
				periodLabel.textContent = '—';
			}
			const qBody = document.querySelector('#seo-web-queries-table tbody');
			if (qBody) qBody.innerHTML = `<tr><td colspan="5">${fallbackMsg}</td></tr>`;
			const pBody = document.querySelector('#seo-web-pages-table tbody');
			if (pBody) pBody.innerHTML = `<tr><td colspan="9">${fallbackMsg}</td></tr>`;
			const dBody = document.querySelector('#seo-web-devices-table tbody');
			if (dBody) dBody.innerHTML = `<tr><td colspan="5">${fallbackMsg}</td></tr>`;
			const cBody = document.querySelector('#seo-web-countries-table tbody');
			if (cBody) cBody.innerHTML = `<tr><td colspan="5">${fallbackMsg}</td></tr>`;
			const apListEl = document.getElementById('seo-web-action-plan-list');
			if (apListEl) {
				apListEl.innerHTML = `<div class="seo-web-card"><div class="seo-web-card__body"><p>${fallbackMsg}</p></div></div>`;
			}
			['#seo-web-conversions-content', '#seo-web-technical-content', '#seo-web-content-intelligence', '#seo-web-reports-content', '#seo-web-roadmap-phases'].forEach((sel) => {
				const el = document.querySelector(sel);
				if (el) el.innerHTML = `<p>${fallbackMsg}</p>`;
			});
		};

		const loadAnalytics = (forceRefresh) => {
			const webId = app.getAttribute('data-web-id');
			if (!webId || webId === '0') return;

			const days = dateSelect ? dateSelect.value : (app.getAttribute('data-date-range') || '28');

			if (refreshBtn) {
				refreshBtn.disabled = true;
				refreshBtn.classList.add('is-loading');
			}

			const formData = new FormData();
			formData.append('action', 'seo_web_get_analytics');
			formData.append('nonce', config.nonce || '');
			formData.append('web_id', webId);
			formData.append('date_range', days);
			if (forceRefresh) {
				formData.append('force_refresh', '1');
			}

			fetch(config.ajaxUrl || '', {
				method: 'POST',
				credentials: 'same-origin',
				body: formData,
			})
				.then((res) => {
					if (!res.ok) {
						throw new Error(`HTTP ${res.status}`);
					}
					return res.json();
				})
				.then((res) => {
					if (!res || !res.success || !res.data) {
						const errMsg = res && res.data && res.data.message ? res.data.message : (i18n.unableLoadAnalytics || 'Không thể tải dữ liệu phân tích.');
						renderAlerts({ general: errMsg });
						clearLoadingStates(errMsg);
						return;
					}

					try {
						currentPayload = res.data;
						renderAlerts(currentPayload.errors);

						if (periodLabel && currentPayload.period) {
							periodLabel.textContent = `${currentPayload.period.start} → ${currentPayload.period.end}`;
						}
						if (cacheBadge) {
							cacheBadge.textContent = currentPayload.from_cache ? (i18n.cached || 'Dữ liệu đệm (Cache)') : (i18n.live || 'Dữ liệu trực tiếp');
						}

						renderKpis(currentPayload.kpis);
						renderPeriodHighlights(currentPayload);
						renderTrendChart(currentPayload.trend);
						renderKeywordAnalytics(currentPayload.keyword_analytics);
						renderQueriesTable();
						renderLandingPages(currentPayload.landing_pages);
						renderConversions(currentPayload.conversions);
						renderTechnicalSeo(currentPayload.technical);
						renderContentIntelligence(currentPayload.content_intelligence, currentPayload.declining_pages);
						renderSimpleTable('#seo-web-devices-table', currentPayload.devices, 'device');
						renderSimpleTable('#seo-web-countries-table', currentPayload.countries, 'country');
						renderActionPlan(currentPayload.action_plan);
						renderSeoReports(currentPayload, dateSelect ? dateSelect.value : 28);
						renderGrowthRoadmap(currentPayload.growth_roadmap);
					} catch (renderErr) {
						const renderMsg = `${i18n.unableLoadAnalytics || 'Không thể hiển thị dữ liệu phân tích.'} (${renderErr.message || 'Render error'})`;
						renderAlerts({ render: renderMsg });
						clearLoadingStates(renderMsg);
					}
				})
				.catch((err) => {
					const detail = err && err.message ? ` (${err.message})` : '';
					const netMsg = `${i18n.ajaxCommFailed || 'Không thể kết nối tới điểm cuối AJAX của WordPress.'}${detail}`;
					renderAlerts({ network: netMsg });
					clearLoadingStates(netMsg);
				})
				.finally(() => {
					if (refreshBtn) {
						refreshBtn.disabled = false;
						refreshBtn.classList.remove('is-loading');
					}
				});
		};

		// Website Switcher
		if (switcher) {
			switcher.addEventListener('change', function () {
				const baseUrl = config.analyticsUrl || 'admin.php?page=seo-web-analytics';
				window.location.href = `${baseUrl}&web_id=${encodeURIComponent(this.value)}`;
			});
		}

		// Date Range & Refresh
		if (dateSelect) {
			dateSelect.addEventListener('change', () => loadAnalytics(false));
		}
		if (refreshBtn) {
			refreshBtn.addEventListener('click', () => loadAnalytics(true));
		}

		// Opportunities Tabs (WAI-ARIA)
		oppTabs.forEach((tab, idx) => {
			tab.addEventListener('click', function () {
				activeOppTab = this.getAttribute('data-opp-tab') || 'striking';
				oppTabs.forEach((t) => {
					const active = t === this;
					t.classList.toggle('nav-tab-active', active);
					t.setAttribute('aria-selected', active ? 'true' : 'false');
					t.setAttribute('tabindex', active ? '0' : '-1');
				});
				renderQueriesTable();
			});

			tab.addEventListener('keydown', function (e) {
				let nextIdx = null;
				if (e.key === 'ArrowRight') nextIdx = (idx + 1) % oppTabs.length;
				else if (e.key === 'ArrowLeft') nextIdx = (idx - 1 + oppTabs.length) % oppTabs.length;
				else if (e.key === 'Home') nextIdx = 0;
				else if (e.key === 'End') nextIdx = oppTabs.length - 1;

				if (nextIdx !== null && oppTabs[nextIdx]) {
					e.preventDefault();
					oppTabs[nextIdx].focus();
					oppTabs[nextIdx].click();
				}
			});
		});

		if (querySearch) {
			querySearch.addEventListener('input', renderQueriesTable);
		}

		// =====================================================================
		// Level-1 Primary Tabs (SEO vs Tạo Blog) + Navigation State Persistence
		// =====================================================================
		const primaryTabs = Array.from(document.querySelectorAll('.seo-web-primary-tabs [data-primary-tab]'));
		const primaryPanels = Array.from(document.querySelectorAll('.seo-web-primary-panel'));
		const currentWebId = app.getAttribute('data-web-id') || '0';
		const currentUserId = config.currentUserId || '0';
		const navStateKey = `seo_web_nav_state_${currentUserId}_${currentWebId}`;

		const readNavState = () => {
			try {
				const raw = window.localStorage.getItem(navStateKey);
				return raw ? JSON.parse(raw) : {};
			} catch (e) {
				return {};
			}
		};

		const writeNavState = (patch) => {
			try {
				const next = Object.assign({}, readNavState(), patch);
				window.localStorage.setItem(navStateKey, JSON.stringify(next));
			} catch (e) {
				// Ignore storage errors.
			}
		};

		const activatePrimaryTab = (target) => {
			primaryTabs.forEach((btn) => {
				btn.classList.toggle('is-active', btn.getAttribute('data-primary-tab') === target);
			});
			primaryPanels.forEach((panel) => {
				panel.hidden = panel.id !== `seo-web-primary-panel-${target}`;
			});
			writeNavState({ primaryTab: target });
			if (target === 'blog') {
				document.dispatchEvent(new CustomEvent('seoWebBlogTabOpened'));
			}
		};

		primaryTabs.forEach((tab) => {
			tab.addEventListener('click', function () {
				activatePrimaryTab(this.getAttribute('data-primary-tab') || 'seo');
			});
		});

		// =====================================================================
		// Dashboard SEO Sub-navigation (9 Modules) & Action Plan Module
		// =====================================================================
		const dashboardTabs = Array.from(document.querySelectorAll('.seo-web-dashboard-tabs [data-dashboard-tab]'));
		const dashboardPanels = Array.from(document.querySelectorAll('.seo-web-dashboard-panel'));
		const apTabCount = document.getElementById('seo-web-action-plan-tab-count');
		const apSummary = document.getElementById('seo-web-action-plan-summary');
		const apRuleFilter = document.getElementById('seo-web-ap-filter-rule');
		const apStatusFilter = document.getElementById('seo-web-ap-filter-status');
		const apList = document.getElementById('seo-web-action-plan-list');

		let actionPlanData = { tasks: [], summary: {}, analyzers: {} };

		const activateSeoSubTab = (target) => {
			dashboardTabs.forEach((btn) => {
				btn.classList.toggle('nav-tab-active', btn.getAttribute('data-dashboard-tab') === target);
			});
			dashboardPanels.forEach((panel) => {
				panel.hidden = panel.id !== `seo-web-dashboard-panel-${target}`;
			});
			writeNavState({ seoSubTab: target });
		};

		dashboardTabs.forEach((tab) => {
			tab.addEventListener('click', function () {
				activateSeoSubTab(this.getAttribute('data-dashboard-tab') || 'overview');
			});
		});

		// Restore saved Primary Tab & SEO Sub-tab per user_id + web_id
		const savedNav = readNavState();
		if (savedNav.seoSubTab && document.getElementById(`seo-web-dashboard-panel-${savedNav.seoSubTab}`)) {
			activateSeoSubTab(savedNav.seoSubTab);
		}
		if (savedNav.primaryTab && document.getElementById(`seo-web-primary-panel-${savedNav.primaryTab}`)) {
			activatePrimaryTab(savedNav.primaryTab);
		}

		const runCrawlBtn = document.getElementById('seo-web-run-crawl-btn');
		if (runCrawlBtn) {
			runCrawlBtn.addEventListener('click', function () {
				const webId = app.getAttribute('data-web-id');
				if (!webId) return;
				const fd = new FormData();
				fd.append('action', 'seo_web_run_crawl');
				fd.append('nonce', config.nonce || '');
				fd.append('web_id', webId);
				if (currentPayload && Array.isArray(currentPayload.landing_pages)) {
					currentPayload.landing_pages.slice(0, 6).forEach((p) => {
						if (p.full_url) fd.append('urls[]', p.full_url);
					});
				}
				runCrawlBtn.disabled = true;
				runCrawlBtn.classList.add('is-loading');
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.crawl && currentPayload) {
							currentPayload.technical = { crawl: res.data.crawl };
							renderTechnicalSeo(currentPayload.technical);
						}
					})
					.finally(() => {
						runCrawlBtn.disabled = false;
						runCrawlBtn.classList.remove('is-loading');
					});
			});
		}

		document.querySelectorAll('.seo-web-report-mode-btn').forEach((btn) => {
			btn.addEventListener('click', function () {
				document.querySelectorAll('.seo-web-report-mode-btn').forEach((b) => b.classList.remove('is-active'));
				this.classList.add('is-active');
				const days = Number(this.getAttribute('data-report-days') || 28);
				if (dateSelect && String(dateSelect.value) !== String(days)) {
					dateSelect.value = String(days);
					loadAnalytics(false);
				} else if (currentPayload) {
					renderSeoReports(currentPayload, days);
				}
			});
		});

		const copyReportBtn = document.getElementById('seo-web-copy-report-btn');
		if (copyReportBtn) {
			copyReportBtn.addEventListener('click', function () {
				if (currentReportText && navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(currentReportText).then(() => {
						const orig = copyReportBtn.textContent;
						copyReportBtn.textContent = i18n.copied || 'Đã sao chép!';
						setTimeout(() => { copyReportBtn.textContent = orig; }, 1500);
					});
				}
			});
		}

		const formatMetricPairs = (baseline, current) => {
			const keys = Object.keys(current || baseline || {});
			if (!keys.length) return '';

			const labelMap = {
				targets_count: 'Số mục tiêu',
				total_impressions: 'Tổng Impressions',
				total_clicks: 'Tổng Clicks',
				avg_ctr: 'CTR TB (%)',
				avg_position: 'Vị trí TB',
				total_sessions: 'Tổng Organic Sessions',
				prev_clicks: 'Clicks kỳ trước',
				clicks_diff: 'Chênh lệch Clicks',
				impressions_diff: 'Chênh lệch Impressions',
				clicks: i18n.metricClicks || 'Clicks',
				impressions: i18n.metricImpressions || 'Impressions',
				ctr: i18n.metricCtr || 'CTR (%)',
				position: i18n.metricPosition || 'Vị trí',
				sessions: i18n.metricSessions || 'Organic Sessions',
				engagement_rate: i18n.metricEngagement || 'Engagement Rate (%)',
				avg_time_sec: i18n.metricAvgTime || 'Thời gian TB (giây)',
			};

			return keys
				.map((k) => {
					const label = labelMap[k] || k;
					const baseVal = baseline && baseline[k] !== undefined ? baseline[k] : '—';
					const currVal = current && current[k] !== undefined ? current[k] : '—';
					return `
						<div class="seo-web-ap-metric">
							<span class="seo-web-ap-metric__label">${escapeHtml(label)}</span>
							<span class="seo-web-ap-metric__values">
								<span class="seo-web-ap-metric__base">${escapeHtml(baseVal)}</span>
								→ <strong>${escapeHtml(currVal)}</strong>
							</span>
						</div>
					`;
				})
				.join('');
		};

		const getStructuredChecklist = (task) => {
			const raw = task && task.checklist;
			if (raw && !Array.isArray(raw) && typeof raw === 'object') {
				return {
					code: raw.code || '',
					targets: Array.isArray(raw.targets) ? raw.targets : [],
					liveChecks: raw.live_checks && typeof raw.live_checks === 'object' ? raw.live_checks : {},
					steps: Array.isArray(raw.steps) ? raw.steps : [],
					urlGuides: Array.isArray(raw.url_guides) ? raw.url_guides : [],
				};
			}
			return {
				code: '',
				targets: [],
				liveChecks: {},
				steps: Array.isArray(raw) ? raw : [],
				urlGuides: [],
			};
		};

		const renderSerpLookupBox = (serp) => {
			if (!serp || typeof serp !== 'object') return '';
			if (!serp.google_search_url) {
				return `<span class="seo-web-ap-chip seo-web-ap-chip--warn">${escapeHtml(serp.status_label || 'Chưa có Query GSC phù hợp')}</span>`;
			}
			const statusCls = serp.status === 'fetched' ? 'ok' : (serp.status === 'error' ? 'err' : 'warn');
			let resultsHtml = '';
			if (serp.status === 'fetched' && Array.isArray(serp.results) && serp.results.length) {
				resultsHtml = `
					<div class="seo-web-ap-serp-results">
						<div class="seo-web-ap-serp-meta">Nguồn: <strong>${escapeHtml(serp.source || '')}</strong> &bull; Thời điểm: ${escapeHtml(serp.checked_at || '')}</div>
						<ol class="seo-web-ap-serp-list">
							${serp.results.map((r) => `
								<li>
									<div><strong>#${escapeHtml(r.rank)}</strong> <a href="${escapeHtml(r.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(r.title || r.url)}</a> <span class="description">(${escapeHtml(r.domain || '')})</span></div>
									${r.snippet ? `<div class="description">${escapeHtml(r.snippet)}</div>` : ''}
								</li>
							`).join('')}
						</ol>
					</div>
				`;
			}
			return `
				<div class="seo-web-ap-serp-wrap">
					<a href="${escapeHtml(serp.google_search_url)}" target="_blank" rel="noopener noreferrer" class="button button-small">Tra cứu Top Google</a>
					<span class="seo-web-ap-chip seo-web-ap-chip--${statusCls}">${escapeHtml(serp.status_label || '')}</span>
					${serp.checked_at ? `<span class="seo-web-ap-serp-time">${escapeHtml(serp.source || '')} • ${escapeHtml(serp.checked_at)}</span>` : ''}
					${resultsHtml}
				</div>
			`;
		};

		const renderTargetsSection = (targets, ruleType) => {
			if (!targets || !targets.length) return '';

			const isDrop = ruleType === 'c04_traffic_drop';
			const isEng = ruleType === 'c03_engagement_gap';
			const hasSerpCol = !isDrop && targets.some((t) => t.serp && t.serp.google_search_url);
			const hasVerdictCol = !isDrop && !isEng && targets.some((t) => t.verdict || t.verdict_note || t.intent);

			const verdictBadge = (t) => {
				const v = String(t.verdict || '');
				const map = {
					optimize: { cls: 'warn', text: 'Cần tối ưu Title/Meta' },
					fix_technical_first: { cls: 'err', text: 'Sửa kỹ thuật trước' },
					improve_ranking_intent: { cls: 'warn', text: 'Cải thiện thứ hạng & Intent' },
					keep: { cls: 'ok', text: 'Giữ nguyên Title/Meta' },
					needs_more_gsc_data: { cls: 'warn', text: 'Theo dõi thêm dữ liệu GSC' },
				};
				const meta = map[v] || (v ? { cls: 'warn', text: v } : null);
				const chip = meta ? `<span class="seo-web-ap-chip seo-web-ap-chip--${meta.cls}">${escapeHtml(meta.text)}</span>` : '';
				const intentChip = t.intent ? `<span class="seo-web-ap-chip seo-web-ap-chip--ok" style="margin-left:4px;">${escapeHtml(t.intent)}</span>` : '';
				const note = t.verdict_note ? `<div class="description" style="margin-top:4px;font-size:12px;">${escapeHtml(t.verdict_note)}</div>` : '';
				return `${chip}${intentChip}${note}` || '—';
			};

			const headerCols = isDrop
				? '<th>URL mục tiêu</th><th class="num">Clicks kỳ trước</th><th class="num">Clicks kỳ này</th><th class="num">Chênh lệch</th><th class="num">Vị trí</th>'
				: isEng
					? `<th>URL mục tiêu</th><th class="num">Organic Sessions</th><th class="num">Clicks (GSC)</th><th class="num">Engagement Rate</th><th class="num">Thời gian TB</th>${hasSerpCol ? '<th>SERP Lookup</th>' : ''}`
					: `<th>URL mục tiêu</th><th>Từ khóa</th><th class="num">Vị trí</th><th class="num">Impressions</th><th class="num">Clicks</th><th class="num">CTR</th>${hasVerdictCol ? '<th>Trạng thái &amp; Nhận định</th>' : ''}${hasSerpCol ? '<th>SERP Lookup</th>' : ''}`;

			const rowsHtml = targets
				.map((t) => {
					const urlDisplay = t.url || t.path || '—';
					const urlLink = t.url && /^https?:\/\//i.test(t.url)
						? `<a href="${escapeHtml(t.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(urlDisplay)}</a>`
						: escapeHtml(urlDisplay);
					const serpCell = hasSerpCol
						? `<td>${t.serp && t.serp.google_search_url ? `<a href="${escapeHtml(t.serp.google_search_url)}" target="_blank" rel="noopener noreferrer" class="button button-small">Tra cứu Top Google</a>` : '<span class="description">Chưa có Query</span>'}</td>`
						: '';

					if (isDrop) {
						return `
							<tr>
								<td class="seo-web-url-cell">${urlLink}</td>
								<td class="num">${formatInt(t.prev_clicks)}</td>
								<td class="num">${formatInt(t.clicks)}</td>
								<td class="num"><span class="seo-web-ap-drop-val">${escapeHtml(t.clicks_diff)} (${escapeHtml(t.clicks_pct)}%)</span></td>
								<td class="num">${Number(t.position || 0).toFixed(1)}</td>
							</tr>
						`;
					}
					if (isEng) {
						return `
							<tr>
								<td class="seo-web-url-cell">${urlLink}</td>
								<td class="num">${formatInt(t.sessions)}</td>
								<td class="num">${formatInt(t.clicks)}</td>
								<td class="num"><span class="seo-web-ap-drop-val">${Number(t.engagement_rate || 0).toFixed(1)}%</span></td>
								<td class="num">${formatDuration(t.avg_time_sec)}</td>
								${serpCell}
							</tr>
						`;
					}
					return `
						<tr>
							<td class="seo-web-url-cell">${urlLink}</td>
							<td><code>${escapeHtml(t.keyword || '—')}</code></td>
							<td class="num">${Number(t.position || 0).toFixed(1)}</td>
							<td class="num">${formatInt(t.impressions)}</td>
							<td class="num">${formatInt(t.clicks)}</td>
							<td class="num">${Number(t.ctr || 0).toFixed(2)}%</td>
							${hasVerdictCol ? `<td>${verdictBadge(t)}</td>` : ''}
							${serpCell}
						</tr>
					`;
				})
				.join('');

			return `
				<div class="seo-web-ap-section">
					<h5 class="seo-web-ap-section__title">1. Danh sách mục tiêu thực tế của website</h5>
					<div class="seo-web-table-wrap">
						<table class="widefat striped seo-web-data-table seo-web-ap-targets-table">
							<thead><tr>${headerCols}</tr></thead>
							<tbody>${rowsHtml}</tbody>
						</table>
					</div>
				</div>
			`;
		};

		const renderStatusChip = (status, text) => {
			const cls = status === 'ok' ? 'ok' : (status === 'missing' ? 'err' : 'warn');
			return `<span class="seo-web-ap-chip seo-web-ap-chip--${cls}">${escapeHtml(text)}</span>`;
		};

		const renderLiveChecksSection = (liveChecks) => {
			const urls = Object.keys(liveChecks || {});
			if (!urls.length) return '';

			const itemsHtml = urls
				.map((url) => {
					const chk = liveChecks[url] || {};
					if (!chk.fetched) {
						return `
							<div class="seo-web-ap-live-item seo-web-ap-live-item--error">
								<div class="seo-web-ap-live-item__head">
									<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(url)}</a>
									<span class="seo-web-ap-chip seo-web-ap-chip--err">${escapeHtml(chk.overall_label || 'Không thể truy cập')}</span>
								</div>
								<p class="description">${escapeHtml(chk.error || 'Không lấy được HTML của trang.')}</p>
							</div>
						`;
					}

					const kwFlags = chk.keyword_checked
						? `<div class="seo-web-ap-live-kw">
								<span>Từ khóa <code>${escapeHtml(chk.keyword_checked)}</code>:</span>
								${renderStatusChip(chk.keyword_in_title ? 'ok' : 'warn', chk.keyword_in_title ? 'Có trong Title' : 'Chưa có trong Title')}
								${renderStatusChip(chk.keyword_in_h1 ? 'ok' : 'warn', chk.keyword_in_h1 ? 'Có trong H1' : 'Chưa có trong H1')}
								${renderStatusChip(chk.keyword_in_intro ? 'ok' : 'warn', chk.keyword_in_intro ? 'Có trong mở bài' : 'Chưa có trong mở bài')}
						   </div>`
						: '';

					return `
						<div class="seo-web-ap-live-item">
							<div class="seo-web-ap-live-item__head">
								<a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(url)}</a>
								<span class="seo-web-ap-chip seo-web-ap-chip--${chk.overall === 'good' ? 'ok' : 'warn'}">${escapeHtml(chk.overall_label || '')}</span>
							</div>
							<div class="seo-web-ap-live-grid">
								<div>
									<strong>&lt;title&gt; (${escapeHtml(chk.title_len || 0)} ký tự):</strong>
									${renderStatusChip(chk.title_status, chk.title_note || '')}
									<div class="seo-web-ap-live-val">${escapeHtml(chk.title || '(Trống)')}</div>
								</div>
								<div>
									<strong>Meta Description (${escapeHtml(chk.meta_len || 0)} ký tự):</strong>
									${renderStatusChip(chk.meta_status, chk.meta_note || '')}
									<div class="seo-web-ap-live-val">${escapeHtml(chk.meta_description || '(Trống)')}</div>
								</div>
								<div>
									<strong>Thẻ H1 (${escapeHtml(chk.h1_count || 0)}):</strong>
									${renderStatusChip(chk.h1_status, chk.h1_note || '')}
									<div class="seo-web-ap-live-val">${escapeHtml(chk.h1_text || '(Không có H1)')}</div>
								</div>
								<div>
									<strong>Cấu trúc nội dung:</strong>
									<div class="seo-web-ap-live-val">Số thẻ H2: <strong>${escapeHtml(chk.h2_count || 0)}</strong> &bull; Độ dài ước tính: <strong>${formatInt(chk.word_count || 0)} từ</strong></div>
								</div>
							</div>
							${kwFlags}
						</div>
					`;
				})
				.join('');

			return `
				<div class="seo-web-ap-section">
					<h5 class="seo-web-ap-section__title">2. Kết quả kiểm tra trực tiếp trang web (Live Page Check)</h5>
					<div class="seo-web-ap-live-list">${itemsHtml}</div>
				</div>
			`;
		};

		const renderUrlGuidesSection = (urlGuides) => {
			if (!Array.isArray(urlGuides) || !urlGuides.length) return '';

			const guidesHtml = urlGuides
				.map((g, idx) => {
					const m = g.metrics || {};
					const tech = g.technical || {};
					const act = g.action_detail || {};
					const prioCls = String(act.priority || 'Medium').toLowerCase() === 'high' ? 'high' : 'medium';

					const queriesHtml = Array.isArray(g.queries) && g.queries.length
						? `<div class="seo-web-ap-ug-queries">
								<strong>Query thực tế từ GSC:</strong>
								${g.queries.map((q) => `
									<div class="seo-web-ap-ug-query-row">
										<div><code>${escapeHtml(q.query)}</code> &bull; Vị trí: <strong>${Number(q.position || 0).toFixed(1)}</strong> &bull; Impr: <strong>${formatInt(q.impressions)}</strong> &bull; Clicks: <strong>${formatInt(q.clicks)}</strong> &bull; CTR: <strong>${Number(q.ctr || 0).toFixed(2)}%</strong></div>
										${renderSerpLookupBox(q.serp)}
									</div>
								`).join('')}
						   </div>`
						: `<div class="seo-web-ap-ug-queries"><span class="description">Chưa có dữ liệu Query chi tiết cho URL này trong top 250 dòng Query×Page của GSC.</span></div>`;

					const compRows = Array.isArray(g.comparison_table) && g.comparison_table.length
						? `<div class="seo-web-table-wrap" style="margin:10px 0;">
								<table class="widefat striped seo-web-data-table seo-web-ap-comp-table">
									<thead><tr><th>Tiêu chí</th><th>Trang hiện tại</th><th>Top 3–10</th><th>Hành động đề xuất</th></tr></thead>
									<tbody>
										${g.comparison_table.map((row) => `
											<tr>
												<td><strong>${escapeHtml(row.criterion)}</strong></td>
												<td>${escapeHtml(row.current)}</td>
												<td>${escapeHtml(row.top)}</td>
												<td>${escapeHtml(row.action)}</td>
											</tr>
										`).join('')}
									</tbody>
								</table>
						   </div>`
						: '';

					return `
						<div class="seo-web-ap-ug-card">
							<div class="seo-web-ap-ug-head">
								<div>
									<strong>URL #${idx + 1}:</strong> <a href="${escapeHtml(g.url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(g.url)}</a>
								</div>
								<div class="seo-web-ap-card__badges">
									<span class="seo-web-ap-badge seo-web-ap-badge--rule">${escapeHtml(g.page_type || 'Page')}</span>
									<span class="seo-web-ap-badge seo-web-ap-badge--priority-${prioCls}">${escapeHtml(g.group_label || '')}</span>
								</div>
							</div>

							<div class="seo-web-ap-ug-meta">
								<span>Clicks: <strong>${formatInt(m.prev_clicks)} → ${formatInt(m.clicks)}</strong> (${escapeHtml(m.clicks_pct)}%)</span>
								<span>Impressions: <strong>${formatInt(m.prev_impressions)} → ${formatInt(m.impressions)}</strong></span>
								<span>CTR: <strong>${m.ctr !== null && m.ctr !== undefined ? Number(m.ctr).toFixed(2) + '%' : 'Chưa có'}</strong></span>
								<span>Vị trí TB: <strong>${m.position !== null && m.position !== undefined ? Number(m.position).toFixed(1) : 'Chưa có'}</strong></span>
								<span>GA4 Sessions: <strong>${m.sessions !== null && m.sessions !== undefined ? formatInt(m.sessions) : 'Chưa có dữ liệu GA4'}</strong></span>
								<span>Engagement: <strong>${m.engagement_rate !== null && m.engagement_rate !== undefined ? Number(m.engagement_rate).toFixed(1) + '%' : 'Chưa có dữ liệu GA4'}</strong></span>
								<span>Indexability: <strong>${escapeHtml(tech.indexable || '')}</strong> &bull; Canonical: <strong>${escapeHtml(tech.canonical || '')}</strong></span>
							</div>

							${queriesHtml}

							<div class="seo-web-ap-ug-actions">
								<div><strong>1. Vấn đề phát hiện:</strong> ${escapeHtml(act.issue || '')}</div>
								<div><strong>2. Nguyên nhân / Giả thuyết:</strong> ${escapeHtml(act.hypothesis || '')}</div>
								<div><strong>3. Hành động cụ thể:</strong> ${escapeHtml(act.action || '')}</div>
								<div><strong>4. Đề xuất nội dung:</strong> ${escapeHtml(act.content_suggestion || '')}</div>
								<div><strong>5. Internal Link:</strong> ${escapeHtml(act.internal_link || '')}</div>
								<div><strong>6. Mức độ ưu tiên:</strong> <span class="seo-web-ap-badge seo-web-ap-badge--priority-${prioCls}">${escapeHtml(act.priority || 'Medium')}</span></div>
								<div><strong>7. Kết quả kỳ vọng:</strong> ${escapeHtml(act.expected_outcome || '')}</div>
							</div>

							<details class="seo-web-ap-ug-comp-details">
								<summary>Xem Checklist đối chiếu Trang hiện tại với Top 3–10 (7 tiêu chí)</summary>
								${compRows}
							</details>
						</div>
					`;
				})
				.join('');

			return `
				<div class="seo-web-ap-section">
					<h5 class="seo-web-ap-section__title">3. Hướng dẫn thao tác từng bước theo từng URL &amp; Query thực tế</h5>
					<div class="seo-web-ap-ug-list">${guidesHtml}</div>
				</div>
			`;
		};

		const buildBriefText = (task) => {
			const priorityLabels = {
				high: i18n.priorityHigh || 'Cao',
				medium: i18n.priorityMedium || 'Trung bình',
				low: i18n.priorityLow || 'Thấp',
			};
			const priorityText = priorityLabels[task.priority] || String(task.priority || '').toUpperCase();
			const structured = getStructuredChecklist(task);

			const lines = [
				`KẾ HOẠCH TỐI ƯU SEO: ${task.title}`,
				`Nhóm: ${task.rule_label || task.rule_type} | Mức độ ưu tiên: ${priorityText}`,
			];
			if (task.diagnosis) lines.push(`Chẩn đoán: ${task.diagnosis}`);

			if (structured.targets.length) {
				lines.push('\n1. Mục tiêu thực tế:');
				structured.targets.forEach((t, idx) => {
					const parts = [`${idx + 1}. ${t.url || t.path || ''}`];
					if (t.keyword) parts.push(`Từ khóa: "${t.keyword}"`);
					if (t.position !== undefined) parts.push(`Vị trí: ${t.position}`);
					if (t.impressions !== undefined) parts.push(`Impr: ${t.impressions}`);
					if (t.clicks !== undefined) parts.push(`Clicks: ${t.clicks}`);
					if (t.ctr !== undefined) parts.push(`CTR: ${t.ctr}%`);
					if (t.intent) parts.push(`Intent: ${t.intent}`);
					if (t.verdict_note) parts.push(`Nhận định: ${t.verdict_note}`);
					if (t.sessions !== undefined) parts.push(`Sessions: ${t.sessions}`);
					if (t.engagement_rate !== undefined) parts.push(`EngRate: ${t.engagement_rate}%`);
					if (t.prev_clicks !== undefined) parts.push(`Kỳ trước: ${t.prev_clicks} -> Kỳ này: ${t.clicks}`);
					lines.push(`   - ${parts.join(' | ')}`);
				});
			}

			const liveUrls = Object.keys(structured.liveChecks || {});
			if (liveUrls.length) {
				lines.push('\n2. Kết quả kiểm tra trang trực tiếp:');
				liveUrls.forEach((u) => {
					const c = structured.liveChecks[u] || {};
					if (!c.fetched) {
						lines.push(`   - ${u}: ${c.overall_label || 'Lỗi'} (${c.error || ''})`);
					} else {
						lines.push(`   - ${u}: Title (${c.title_len} ký tự: "${c.title}") | Meta (${c.meta_len} ký tự: "${c.meta_description}") | H1: ${c.h1_count} | H2: ${c.h2_count} | ~${c.word_count} từ`);
					}
				});
			}

			if (structured.urlGuides.length) {
				lines.push('\n3. Hướng dẫn chi tiết theo từng URL & Query thực tế:');
				structured.urlGuides.forEach((g, idx) => {
					const m = g.metrics || {};
					const act = g.action_detail || {};
					lines.push(`\n   [URL #${idx + 1}] ${g.url} (${g.page_type}) — ${g.group_label}`);
					lines.push(`   - Số liệu: Clicks ${m.prev_clicks} -> ${m.clicks} (${m.clicks_pct}%), Impr ${m.prev_impressions} -> ${m.impressions}, Vị trí TB: ${m.position ?? 'Chưa có'}, Engagement: ${m.engagement_rate !== null && m.engagement_rate !== undefined ? m.engagement_rate + '%' : 'Chưa có'}`);
					if (Array.isArray(g.queries) && g.queries.length) {
						lines.push('   - Query GSC & SERP:');
						g.queries.forEach((q) => {
							const serpInfo = q.serp ? `[${q.serp.status_label}] ${q.serp.google_search_url}` : '';
							lines.push(`     * "${q.query}" (Pos ${q.position}, Impr ${q.impressions}, Clicks ${q.clicks}, CTR ${q.ctr}%) ${serpInfo}`);
						});
					}
					lines.push(`   - Vấn đề: ${act.issue || ''}`);
					lines.push(`   - Nguyên nhân/Giả thuyết: ${act.hypothesis || ''}`);
					lines.push(`   - Hành động cụ thể: ${act.action || ''}`);
					lines.push(`   - Đề xuất nội dung: ${act.content_suggestion || ''}`);
					lines.push(`   - Internal Link: ${act.internal_link || ''}`);
					lines.push(`   - Ưu tiên: ${act.priority || 'Medium'} | Kỳ vọng: ${act.expected_outcome || ''}`);
				});
			} else if (structured.steps.length) {
				lines.push('\n3. Hướng dẫn thao tác:');
				structured.steps.forEach((step) => lines.push(`   - ${step}`));
			}

			const impact = task.impact_tracking && typeof task.impact_tracking === 'object' ? task.impact_tracking : null;
			const prevRound = impact && impact.last_round && impact.last_round.checkpoint ? impact.last_round.checkpoint : null;
			const currEval = impact && ((impact.checkpoints && ((impact.checkpoints['28d'] && impact.checkpoints['28d'].status === 'completed' && impact.checkpoints['28d']) || (impact.checkpoints['14d'] && impact.checkpoints['14d'].status === 'completed' && impact.checkpoints['14d']))) || impact.manual_check);
			const roundToAttach = prevRound || (currEval && currEval.verdict === 'underperformed' ? currEval : null);

			if (roundToAttach && roundToAttach.before && roundToAttach.after) {
				lines.push(`\n4. KẾT QUẢ ĐO LƯỜNG LẦN TRƯỚC (${roundToAttach.window_label || 'Sau tối ưu'} — ${roundToAttach.verdict_label || ''}):`);
				lines.push(`   - Clicks: ${roundToAttach.before.clicks} -> ${roundToAttach.after.clicks}`);
				lines.push(`   - CTR: ${roundToAttach.before.ctr}% -> ${roundToAttach.after.ctr}%`);
				lines.push(`   - Vị trí TB: ${roundToAttach.before.position} -> ${roundToAttach.after.position}`);
				lines.push(`   - Organic Sessions: ${roundToAttach.before.sessions} -> ${roundToAttach.after.sessions}`);
				lines.push(`   - Engagement Rate: ${roundToAttach.before.engagement_rate}% -> ${roundToAttach.after.engagement_rate}%`);
				if (roundToAttach.summary) lines.push(`   - Nhận xét: ${roundToAttach.summary}`);
				lines.push('   => Đề xuất hướng tối ưu lần 2 khác biệt và hiệu quả hơn dựa trên kết quả chưa đạt kỳ vọng ở trên.');
			}

			if (task.user_note) lines.push(`\nGhi chú nhóm: ${task.user_note}`);
			return lines.join('\n');
		};

		const formatDateVi = (ymd) => {
			if (!ymd || typeof ymd !== 'string') return '';
			const parts = ymd.split('-');
			return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : ymd;
		};

		const renderImpactDelta = (val, suffix, invertGood) => {
			const num = Number(val || 0);
			if (num === 0) return `<span class="seo-web-ap-delta seo-web-ap-delta--flat">0${suffix || ''}</span>`;
			const isGood = invertGood ? num > 0 : num > 0;
			const cls = isGood ? 'up' : 'down';
			const sign = num > 0 ? '+' : '';
			return `<span class="seo-web-ap-delta seo-web-ap-delta--${cls}">${sign}${num}${suffix || ''}</span>`;
		};

		const renderImpactWindowBox = (cp) => {
			if (!cp || cp.status !== 'completed' || !cp.before || !cp.after) return '';
			const d = cp.deltas || {};
			const v = String(cp.verdict || '');
			const verdictCls = (v === 'improved' || v === 'positive')
				? 'ok'
				: ((v === 'monitoring' || v === 'no_clear_change') ? 'warn' : 'err');
			const nextStepsHtml = Array.isArray(cp.next_steps) && cp.next_steps.length
				? `<ul class="seo-web-ap-checklist" style="margin-top:8px;">${cp.next_steps.map((s) => `<li>${escapeHtml(s)}</li>`).join('')}</ul>`
				: '';
			const liveCompHtml = Array.isArray(cp.live_comparison) && cp.live_comparison.length
				? `<div class="description" style="margin-top:6px;">${cp.live_comparison.map((lc) => {
					const flags = [
						lc.still_noindex ? 'Cảnh báo: vẫn còn noindex' : 'Index: bình thường',
						lc.title_changed ? 'Title đã cập nhật' : 'Title giữ nguyên',
						lc.meta_changed ? 'Meta đã cập nhật' : 'Meta giữ nguyên',
					];
					return `&bull; <code>${escapeHtml(lc.url)}</code>: ${escapeHtml(flags.join(' | '))}`;
				}).join('<br>')}</div>`
				: '';

			return `
				<div class="seo-web-ap-impact-window">
					<div class="seo-web-ap-impact-window__head">
						<strong>Đợt ${escapeHtml(cp.window_label || cp.window || '')}</strong>
						<span class="seo-web-ap-impact-period">(${escapeHtml(formatDateVi(cp.before_period && cp.before_period.start))}–${escapeHtml(formatDateVi(cp.before_period && cp.before_period.end))} vs ${escapeHtml(formatDateVi(cp.after_period && cp.after_period.start))}–${escapeHtml(formatDateVi(cp.after_period && cp.after_period.end))})</span>
						<span class="seo-web-ap-chip seo-web-ap-chip--${verdictCls}">${escapeHtml(cp.verdict_label || '')}</span>
					</div>
					<div class="seo-web-ap-impact-grid">
						<div class="seo-web-ap-impact-stat">
							<span>Impressions</span>
							<strong>${formatInt(cp.before.impressions)} → ${formatInt(cp.after.impressions)}</strong>
							${renderImpactDelta(d.impressions_diff, '')}
						</div>
						<div class="seo-web-ap-impact-stat">
							<span>Clicks</span>
							<strong>${formatInt(cp.before.clicks)} → ${formatInt(cp.after.clicks)}</strong>
							${renderImpactDelta(d.clicks_pct, '%')}
						</div>
						<div class="seo-web-ap-impact-stat">
							<span>CTR</span>
							<strong>${Number(cp.before.ctr || 0).toFixed(2)}% → ${Number(cp.after.ctr || 0).toFixed(2)}%</strong>
							${renderImpactDelta(d.ctr_diff, '%')}
						</div>
						<div class="seo-web-ap-impact-stat">
							<span>Vị trí TB</span>
							<strong>${Number(cp.before.position || 0).toFixed(1)} → ${Number(cp.after.position || 0).toFixed(1)}</strong>
							${renderImpactDelta(d.position_gain, ' bậc')}
						</div>
						<div class="seo-web-ap-impact-stat">
							<span>Organic Sessions</span>
							<strong>${formatInt(cp.before.sessions)} → ${formatInt(cp.after.sessions)}</strong>
							${renderImpactDelta(d.sessions_pct, '%')}
						</div>
						<div class="seo-web-ap-impact-stat">
							<span>Engagement Rate</span>
							<strong>${Number(cp.before.engagement_rate || 0).toFixed(1)}% → ${Number(cp.after.engagement_rate || 0).toFixed(1)}%</strong>
							${renderImpactDelta(d.engagement_diff, '%')}
						</div>
					</div>
					${cp.summary ? `<p class="seo-web-ap-impact-summary">${escapeHtml(cp.summary)}</p>` : ''}
					${liveCompHtml}
					${nextStepsHtml}
				</div>
			`;
		};

		const renderImpactTrackingSection = (task) => {
			const impact = task && task.impact_tracking && typeof task.impact_tracking === 'object' ? task.impact_tracking : null;
			if (!impact) return '';

			if (task.status !== 'completed') {
				const preSnap = impact.pre_fix_snapshot && Array.isArray(impact.pre_fix_snapshot.url_snapshots) && impact.pre_fix_snapshot.url_snapshots.length
					? `<div class="description" style="margin-top:4px;">Đã chụp Baseline Snapshot trước khi fix (${escapeHtml(impact.pre_fix_snapshot.captured_at || '')}): ${impact.pre_fix_snapshot.url_snapshots.slice(0, 3).map((s) => `<code>${escapeHtml(s.focus_keyword || s.url)}</code> (Pos ${Number((s.primary_group && s.primary_group.position) || 0).toFixed(1)}, CTR ${Number((s.primary_group && s.primary_group.ctr) || 0).toFixed(2)}%)`).join(', ')}</div>`
					: '';
				if (impact.last_round && impact.last_round.checkpoint) {
					return `
						<div class="seo-web-ap-section seo-web-ap-impact-box seo-web-ap-impact-box--reopened">
							<h5 class="seo-web-ap-section__title">Đang tối ưu lần ${escapeHtml(impact.round || 2)} (Lưu kết quả đo lường lần ${escapeHtml(impact.last_round.round || 1)})</h5>
							${preSnap}
							${renderImpactWindowBox(impact.last_round.checkpoint)}
						</div>
					`;
				}
				return preSnap ? `<div class="seo-web-ap-section seo-web-ap-impact-box">${preSnap}</div>` : '';
			}

			const nowSec = Math.floor(Date.now() / 1000);
			const completedTs = Number(impact.completed_ts || 0);
			const elapsedDays = completedTs > 0 ? Math.max(0, Math.floor((nowSec - completedTs) / 86400)) : 0;
			const cp14 = impact.checkpoints && impact.checkpoints['14d'] ? impact.checkpoints['14d'] : null;
			const cp28 = impact.checkpoints && impact.checkpoints['28d'] ? impact.checkpoints['28d'] : null;
			const manualCp = impact.manual_check || null;

			let progressBadge = '';
			if (cp28 && cp28.status === 'completed') {
				progressBadge = `<span class="seo-web-ap-chip seo-web-ap-chip--ok">Đã hoàn tất đo lường 14 & 28 ngày</span>`;
			} else if (cp14 && cp14.status === 'completed') {
				const due28 = cp28 && cp28.due_date ? formatDateVi(cp28.due_date) : '';
				progressBadge = `<span class="seo-web-ap-chip seo-web-ap-chip--ok">Đã có kết quả 14 ngày${due28 ? ` — Đợt 2 (28 ngày) dự kiến ngày ${escapeHtml(due28)}` : ''}</span>`;
			} else {
				const due14 = cp14 && cp14.due_date ? formatDateVi(cp14.due_date) : '';
				progressBadge = `<span class="seo-web-ap-chip seo-web-ap-chip--warn">Đang theo dõi (Đã hoàn tất ${elapsedDays} ngày trước${due14 ? ` — Dự kiến có kết quả đợt 1 vào ngày ${escapeHtml(due14)}` : ''})</span>`;
			}

			const windowsHtml = [
				renderImpactWindowBox(cp28),
				renderImpactWindowBox(cp14),
				(!cp14 || cp14.status !== 'completed') && (!cp28 || cp28.status !== 'completed') ? renderImpactWindowBox(manualCp) : '',
			]
				.filter(Boolean)
				.join('');

			const latestEval = (cp28 && cp28.status === 'completed' ? cp28 : null)
				|| (cp14 && cp14.status === 'completed' ? cp14 : null)
				|| manualCp;

			const reopenBtnHtml = latestEval && (latestEval.verdict === 'needs_review' || latestEval.verdict === 'underperformed')
				? `<button type="button" class="button seo-web-ap-reopen-btn" data-task-id="${escapeHtml(task.id)}">Mở lại &amp; Tối ưu lần 2</button>`
				: '';
			const snapList = Array.isArray(impact.url_snapshots) && impact.url_snapshots.length
				? `<div class="description" style="margin-bottom:8px;"><strong>Baseline Snapshot (${escapeHtml(impact.completed_at || '')}):</strong> ${impact.url_snapshots.slice(0, 3).map((s) => {
					const pg = s.primary_group || {};
					const ts = s.technical_snapshot || {};
					return `<code>${escapeHtml(s.focus_keyword || s.url)}</code> (Pos ${Number(pg.position || 0).toFixed(1)}, Impr ${formatInt(pg.impressions)}, CTR ${Number(pg.ctr || 0).toFixed(2)}%${ts.title ? `, Title ${ts.title_len || ts.title.length}ch` : ''})`;
				}).join(' • ')}</div>`
				: '';

			return `
				<div class="seo-web-ap-section seo-web-ap-impact-box">
					<div class="seo-web-ap-impact-head">
						<h5 class="seo-web-ap-section__title">Theo dõi hiệu quả sau tối ưu (14–28 ngày)</h5>
						${progressBadge}
					</div>
					${snapList}
					${windowsHtml || '<p class="description">Hệ thống sẽ tự động đối chiếu dữ liệu GSC &amp; GA4 hàng ngày khi đủ mốc 14 ngày và 28 ngày (đã tính độ trễ 3 ngày của GSC).</p>'}
					<div class="seo-web-ap-impact-actions">
						<button type="button" class="button button-secondary seo-web-ap-check-impact-btn" data-task-id="${escapeHtml(task.id)}">Kiểm tra hiệu quả ngay</button>
						${reopenBtnHtml}
						<span class="seo-web-ap-impact-msg" id="seo-web-ap-impact-msg-${escapeHtml(task.id)}"></span>
					</div>
				</div>
			`;
		};

		const renderActionPlanList = () => {
			if (!apList) return;
			const tasks = Array.isArray(actionPlanData.tasks) ? actionPlanData.tasks : [];
			const ruleVal = apRuleFilter ? apRuleFilter.value : 'all';
			const statusVal = apStatusFilter ? apStatusFilter.value : 'all';

			const filtered = tasks.filter((t) => {
				if (ruleVal !== 'all' && t.rule_type !== ruleVal) return false;
				if (statusVal !== 'all' && t.status !== statusVal) return false;
				return true;
			});

			if (!filtered.length) {
				apList.innerHTML = `
					<div class="seo-web-card">
						<div class="seo-web-card__body">
							<p>${escapeHtml(tasks.length ? (i18n.noMatchingTasks || 'Không có công việc nào khớp với bộ lọc đã chọn.') : (i18n.noTasksYet || 'Chưa có công việc tối ưu nào được tạo cho khoảng thời gian này.'))}</p>
						</div>
					</div>
				`;
				return;
			}

			const priorityLabels = {
				high: i18n.priorityHigh || 'Cao',
				medium: i18n.priorityMedium || 'Trung bình',
				low: i18n.priorityLow || 'Thấp',
			};

			apList.innerHTML = filtered
				.map((task) => {
					const structured = getStructuredChecklist(task);
					const targetsHtml = renderTargetsSection(structured.targets, task.rule_type);
					const liveChecksHtml = renderLiveChecksSection(structured.liveChecks);
					const impactHtml = renderImpactTrackingSection(task);
					const formatStepHtml = (stepText) => {
						const raw = String(stepText || '');
						const m = raw.match(/^(Bước\s+\d+(?:\s*\([^)]+\))?\s*:)\s*(.*)$/i);
						if (m) {
							return `<strong>${escapeHtml(m[1])}</strong> ${escapeHtml(m[2])}`;
						}
						return escapeHtml(raw);
					};
					const stepsHtml = structured.urlGuides.length
						? renderUrlGuidesSection(structured.urlGuides)
						: (structured.steps.length
							? `<div class="seo-web-ap-section">
									<h5 class="seo-web-ap-section__title">3. Hướng dẫn thao tác từng bước</h5>
									<ul class="seo-web-ap-checklist seo-web-ap-steps">${structured.steps.map((item) => `<li>${formatStepHtml(item)}</li>`).join('')}</ul>
							   </div>`
							: '');

					const historyHtml = Array.isArray(task.history_log) && task.history_log.length
						? `<ul>${task.history_log
								.slice()
								.reverse()
								.map((h) => `<li><strong>${escapeHtml(h.at || h.timestamp || '')}</strong> — ${escapeHtml(h.event || h.action || '')}${h.detail || h.note ? ': ' + escapeHtml(h.detail || h.note) : ''}</li>`)
								.join('')}</ul>`
						: `<p>${escapeHtml(i18n.noActivityYet || 'Chưa có lịch sử hoạt động.')}</p>`;

					const savedNoteHtml = task.user_note
						? `<div class="seo-web-ap-saved-note"><strong>${escapeHtml(i18n.noteLabel || 'Ghi chú:')}</strong> ${escapeHtml(task.user_note)}</div>`
						: '';

					const statusOptions = [
						{ value: 'pending', label: i18n.statusPending || 'Chưa làm' },
						{ value: 'in_progress', label: i18n.statusInProgress || 'Đang làm' },
						{ value: 'completed', label: i18n.statusCompleted || 'Đã hoàn tất' },
						{ value: 'dismissed', label: i18n.statusDismissed || 'Bỏ qua' },
					]
						.map((opt) => `<option value="${opt.value}" ${task.status === opt.value ? 'selected' : ''}>${escapeHtml(opt.label)}</option>`)
						.join('');

					const priorityText = priorityLabels[task.priority] || task.priority;
					const urlTargets = structured.targets.filter((t) => /^https?:\/\//i.test(String(t)));
					const auditControlHtml = urlTargets.length
						? `<div class="seo-web-ap-audit-bar" style="margin-top:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
								${urlTargets.length > 1
									? `<select class="seo-web-ap-audit-url-select" data-task-id="${escapeHtml(task.id)}">${urlTargets.map((u) => `<option value="${escapeHtml(u)}">${escapeHtml(u)}</option>`).join('')}</select>`
									: `<input type="hidden" class="seo-web-ap-audit-url-select" data-task-id="${escapeHtml(task.id)}" value="${escapeHtml(urlTargets[0])}" />`
								}
								<button type="button" class="button button-primary seo-web-ap-ai-audit-btn" data-task-id="${escapeHtml(task.id)}">Phân tích Micro-Audit AI (4 khối)</button>
							</div>
							<div class="seo-web-ap-ai-audit-box" id="seo-web-ap-ai-audit-${escapeHtml(task.id)}" style="margin-top:10px;padding:12px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;" hidden></div>`
						: '';

					return `
						<article class="seo-web-card seo-web-ap-card seo-web-ap-card--${escapeHtml(task.priority)} seo-web-ap-card--${escapeHtml(task.status)}" data-task-id="${escapeHtml(task.id)}">
							<div class="seo-web-card__body">
								<div class="seo-web-ap-card__top">
									<div class="seo-web-ap-card__badges">
										<span class="seo-web-ap-badge seo-web-ap-badge--rule">${escapeHtml(task.rule_label || task.rule_type)}</span>
										<span class="seo-web-ap-badge seo-web-ap-badge--priority-${escapeHtml(task.priority)}">${escapeHtml(i18n.priorityLabel || 'Mức độ:')} ${escapeHtml(priorityText)}</span>
									</div>
									<div class="seo-web-ap-card__controls">
										<select class="seo-web-ap-status-select" data-task-id="${escapeHtml(task.id)}" aria-label="Trạng thái công việc">
											${statusOptions}
										</select>
										<button type="button" class="button button-small seo-web-ap-copy-btn" data-task-id="${escapeHtml(task.id)}">${escapeHtml(i18n.copyBrief || 'Sao chép tóm tắt / Prompt tối ưu')}</button>
									</div>
								</div>

								<h4 class="seo-web-ap-card__title">${escapeHtml(task.title)}</h4>

								<div class="seo-web-ap-metrics">
									${formatMetricPairs(task.baseline_metrics, task.current_metrics)}
								</div>

								<p class="seo-web-ap-diagnosis">${escapeHtml(task.diagnosis)}</p>

								${targetsHtml}
								${liveChecksHtml}
								${stepsHtml}
								${auditControlHtml}
								${impactHtml}

								<div class="seo-web-ap-footer">
									${savedNoteHtml}
									<div class="seo-web-ap-note-row">
										<input type="text" class="regular-text seo-web-ap-note-input" data-task-id="${escapeHtml(task.id)}" placeholder="${escapeHtml(i18n.notePlaceholder || 'Thêm ghi chú tối ưu (vd: Đã cập nhật thẻ H1 và Meta Description)...')}" />
										<button type="button" class="button seo-web-ap-save-note-btn" data-task-id="${escapeHtml(task.id)}">${escapeHtml(i18n.saveNote || 'Lưu ghi chú')}</button>
										<button type="button" class="button-link seo-web-ap-toggle-history" data-task-id="${escapeHtml(task.id)}">${escapeHtml(i18n.historyLabel || 'Lịch sử')} (${Array.isArray(task.history_log) ? task.history_log.length : 0})</button>
									</div>
									<div class="seo-web-ap-history" id="seo-web-ap-history-${escapeHtml(task.id)}" hidden>
										${historyHtml}
									</div>
								</div>
							</div>
						</article>
					`;
				})
				.join('');
		};

		const renderActionPlan = (ap) => {
			actionPlanData = ap && typeof ap === 'object' ? ap : { tasks: [], summary: {}, analyzers: {} };
			const summary = actionPlanData.summary || {};
			const activeCount = Number(summary.pending || 0) + Number(summary.in_progress || 0);

			if (apTabCount) {
				apTabCount.textContent = String(activeCount);
			}

			if (apSummary) {
				apSummary.innerHTML = `
					<span class="seo-web-ap-pill">${escapeHtml(i18n.totalTasks || 'Tổng số:')} ${escapeHtml(summary.total || 0)}</span>
					<span class="seo-web-ap-pill seo-web-ap-pill--high">${escapeHtml(i18n.highPriorityOpen || 'Ưu tiên cao đang mở:')} ${escapeHtml(summary.high || 0)}</span>
					<span class="seo-web-ap-pill seo-web-ap-pill--progress">${escapeHtml(i18n.inProgressCount || 'Đang thực hiện:')} ${escapeHtml(summary.in_progress || 0)}</span>
					<span class="seo-web-ap-pill seo-web-ap-pill--done">${escapeHtml(i18n.completedCount || 'Hoàn thành:')} ${escapeHtml(summary.completed || 0)}</span>
				`;
			}

			if (apRuleFilter && actionPlanData.analyzers) {
				const prevVal = apRuleFilter.value;
				const opts = [`<option value="all">${escapeHtml(i18n.allAnalyzers || 'Tất cả bộ phân tích')}</option>`];
				Object.keys(actionPlanData.analyzers).forEach((key) => {
					opts.push(`<option value="${escapeHtml(key)}">${escapeHtml(actionPlanData.analyzers[key])}</option>`);
				});
				apRuleFilter.innerHTML = opts.join('');
				if (prevVal && apRuleFilter.querySelector(`option[value="${prevVal}"]`)) {
					apRuleFilter.value = prevVal;
				}
			}

			renderActionPlanList();
		};

		if (apRuleFilter) apRuleFilter.addEventListener('change', renderActionPlanList);
		if (apStatusFilter) apStatusFilter.addEventListener('change', renderActionPlanList);

		if (apList) {
			apList.addEventListener('change', function (e) {
				const select = e.target.closest('.seo-web-ap-status-select');
				if (!select) return;
				const taskId = select.getAttribute('data-task-id');
				const newStatus = select.value;

				const fd = new FormData();
				fd.append('action', 'seo_web_action_plan_update_status');
				fd.append('nonce', config.nonce || '');
				fd.append('task_id', taskId);
				fd.append('status', newStatus);

				select.disabled = true;
				fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
					.then((r) => r.json())
					.then((res) => {
						if (res && res.success && res.data && res.data.task) {
							const idx = actionPlanData.tasks.findIndex((t) => String(t.id) === String(taskId));
							if (idx !== -1) {
								actionPlanData.tasks[idx] = Object.assign({}, actionPlanData.tasks[idx], res.data.task);
							}
							// Recompute summary counts cleanly
							const s = { total: actionPlanData.tasks.length, pending: 0, in_progress: 0, completed: 0, dismissed: 0, high: 0 };
							actionPlanData.tasks.forEach((t) => {
								if (s[t.status] !== undefined) s[t.status]++;
								if (t.priority === 'high' && (t.status === 'pending' || t.status === 'in_progress')) s.high++;
							});
							actionPlanData.summary = s;
							renderActionPlan(actionPlanData);
						}
					})
					.finally(() => {
						select.disabled = false;
					});
			});

			apList.addEventListener('click', function (e) {
				const noteBtn = e.target.closest('.seo-web-ap-save-note-btn');
				if (noteBtn) {
					const taskId = noteBtn.getAttribute('data-task-id');
					const input = apList.querySelector(`.seo-web-ap-note-input[data-task-id="${taskId}"]`);
					const note = input ? input.value.trim() : '';
					if (!note) return;

					const fd = new FormData();
					fd.append('action', 'seo_web_action_plan_add_note');
					fd.append('nonce', config.nonce || '');
					fd.append('task_id', taskId);
					fd.append('note', note);

					noteBtn.disabled = true;
					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data && res.data.task) {
								const idx = actionPlanData.tasks.findIndex((t) => String(t.id) === String(taskId));
								if (idx !== -1) {
									actionPlanData.tasks[idx] = Object.assign({}, actionPlanData.tasks[idx], res.data.task);
								}
								renderActionPlanList();
							}
						})
						.finally(() => {
							noteBtn.disabled = false;
						});
					return;
				}

				const historyBtn = e.target.closest('.seo-web-ap-toggle-history');
				if (historyBtn) {
					const taskId = historyBtn.getAttribute('data-task-id');
					const box = document.getElementById(`seo-web-ap-history-${taskId}`);
					if (box) box.hidden = !box.hidden;
					return;
				}

				const auditBtn = e.target.closest('.seo-web-ap-ai-audit-btn');
				if (auditBtn) {
					const taskId = auditBtn.getAttribute('data-task-id');
					const urlEl = apList.querySelector(`.seo-web-ap-audit-url-select[data-task-id="${taskId}"]`);
					const targetUrl = urlEl ? urlEl.value.trim() : '';
					const box = document.getElementById(`seo-web-ap-ai-audit-${taskId}`);
					if (!targetUrl || !box) return;

					const webSelect = document.getElementById('seo-web-selector');
					const webId = webSelect ? webSelect.value : '0';
					const fd = new FormData();
					fd.append('action', 'seo_web_action_plan_ai_audit');
					fd.append('nonce', config.nonce || '');
					fd.append('web_id', webId);
					fd.append('task_id', taskId);
					fd.append('url', targetUrl);

					auditBtn.disabled = true;
					box.hidden = false;
					box.innerHTML = '<p style="margin:0;">Đang phân tích dữ liệu GSC/GA4 + HTML thực tế và sinh kế hoạch 4 khối...</p>';

					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data && res.data.report) {
								const reportText = String(res.data.report);
								box.innerHTML = `
									<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;gap:8px;flex-wrap:wrap;">
										<strong>Micro-Audit AI (${escapeHtml(res.data.model || 'AI')}) - ${escapeHtml(res.data.url || targetUrl)}</strong>
										<button type="button" class="button button-small seo-web-ap-copy-audit-btn">Sao chép kế hoạch</button>
									</div>
									<pre style="white-space:pre-wrap;font-family:inherit;font-size:13px;line-height:1.55;margin:0;">${escapeHtml(reportText)}</pre>
								`;
								const copyAuditBtn = box.querySelector('.seo-web-ap-copy-audit-btn');
								if (copyAuditBtn && navigator.clipboard) {
									copyAuditBtn.addEventListener('click', () => {
										navigator.clipboard.writeText(reportText);
										copyAuditBtn.textContent = 'Đã sao chép';
									});
								}
							} else {
								const msg = res && res.data && res.data.message ? res.data.message : 'Không thể sinh Micro-Audit AI.';
								box.innerHTML = `<p style="color:#b91c1c;margin:0;">${escapeHtml(msg)}</p>`;
							}
						})
						.catch(() => {
							box.innerHTML = '<p style="color:#b91c1c;margin:0;">Lỗi kết nối khi chạy Micro-Audit AI.</p>';
						})
						.finally(() => {
							auditBtn.disabled = false;
						});
					return;
				}

				const copyBtn = e.target.closest('.seo-web-ap-copy-btn');
				if (copyBtn) {
					const taskId = copyBtn.getAttribute('data-task-id');
					const task = (actionPlanData.tasks || []).find((t) => String(t.id) === String(taskId));
					if (task && navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(buildBriefText(task)).then(() => {
							const orig = copyBtn.textContent;
							copyBtn.textContent = i18n.copied || 'Đã sao chép!';
							setTimeout(() => {
								copyBtn.textContent = orig;
							}, 1500);
						});
					}
					return;
				}

				const checkImpactBtn = e.target.closest('.seo-web-ap-check-impact-btn');
				if (checkImpactBtn) {
					const taskId = checkImpactBtn.getAttribute('data-task-id');
					const msgEl = document.getElementById(`seo-web-ap-impact-msg-${taskId}`);
					const fd = new FormData();
					fd.append('action', 'seo_web_check_task_impact');
					fd.append('nonce', config.nonce || '');
					fd.append('task_id', taskId);

					checkImpactBtn.disabled = true;
					checkImpactBtn.classList.add('is-loading');
					if (msgEl) msgEl.textContent = 'Đang đối chiếu dữ liệu GSC & GA4...';

					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data && res.data.task) {
								const idx = actionPlanData.tasks.findIndex((t) => String(t.id) === String(taskId));
								if (idx !== -1) {
									actionPlanData.tasks[idx] = Object.assign({}, actionPlanData.tasks[idx], res.data.task);
								}
								renderActionPlanList();
								const newMsgEl = document.getElementById(`seo-web-ap-impact-msg-${taskId}`);
								if (newMsgEl && res.data.message) {
									newMsgEl.textContent = res.data.message;
								}
							} else {
								const errMsg = res && res.data && res.data.message ? res.data.message : 'Không thể kiểm tra hiệu quả.';
								if (msgEl) msgEl.textContent = errMsg;
							}
						})
						.catch(() => {
							if (msgEl) msgEl.textContent = 'Lỗi kết nối khi kiểm tra hiệu quả.';
						})
						.finally(() => {
							checkImpactBtn.disabled = false;
							checkImpactBtn.classList.remove('is-loading');
						});
					return;
				}

				const reopenBtn = e.target.closest('.seo-web-ap-reopen-btn');
				if (reopenBtn) {
					const taskId = reopenBtn.getAttribute('data-task-id');
					const fd = new FormData();
					fd.append('action', 'seo_web_action_plan_update_status');
					fd.append('nonce', config.nonce || '');
					fd.append('task_id', taskId);
					fd.append('status', 'in_progress');
					fd.append('note', 'Mở lại để tối ưu lần 2 sau kết quả đo lường chưa đạt kỳ vọng.');

					reopenBtn.disabled = true;
					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: fd })
						.then((r) => r.json())
						.then((res) => {
							if (res && res.success && res.data && res.data.task) {
								const idx = actionPlanData.tasks.findIndex((t) => String(t.id) === String(taskId));
								if (idx !== -1) {
									actionPlanData.tasks[idx] = Object.assign({}, actionPlanData.tasks[idx], res.data.task);
								}
								const s = { total: actionPlanData.tasks.length, pending: 0, in_progress: 0, completed: 0, dismissed: 0, high: 0 };
								actionPlanData.tasks.forEach((t) => {
									if (s[t.status] !== undefined) s[t.status]++;
									if (t.priority === 'high' && (t.status === 'pending' || t.status === 'in_progress')) s.high++;
								});
								actionPlanData.summary = s;
								renderActionPlan(actionPlanData);
							}
						})
						.finally(() => {
							reopenBtn.disabled = false;
						});
				}
			});
		}

		loadAnalytics(false);
	});
})();
