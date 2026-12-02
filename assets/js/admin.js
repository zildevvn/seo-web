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

		// 1. Settings Tabs
		const tabs = document.querySelectorAll('.seo-web-tabs .nav-tab');
		const panels = document.querySelectorAll('.seo-web-tab-panel');

		const activateTab = (tabName) => {
			tabs.forEach((tab) => {
				const isMatch = tab.getAttribute('data-tab') === tabName;
				tab.classList.toggle('nav-tab-active', isMatch);
				tab.setAttribute('aria-selected', isMatch ? 'true' : 'false');
			});

			panels.forEach((panel) => {
				const isMatch = panel.id === 'tab-' + tabName;
				panel.classList.toggle('is-active', isMatch);
				panel.hidden = !isMatch;
			});
		};

		tabs.forEach((tab) => {
			tab.addEventListener('click', function (e) {
				e.preventDefault();
				const tabName = this.getAttribute('data-tab');
				if (tabName) {
					activateTab(tabName);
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
					showNotice(uploadNotice, i18n.selectFile || 'Please select a .json file.', 'error');
					return;
				}

				uploadBtn.disabled = true;
				showNotice(uploadNotice, i18n.uploading || 'Uploading...', '');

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
								credBadge.textContent = 'Configured';
								credBadge.classList.remove('seo-web-badge--paused');
								credBadge.classList.add('seo-web-badge--active');
							}
							fileInput.value = '';
							showNotice(uploadNotice, res.data.message || 'Saved.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : 'Upload failed.';
							showNotice(uploadNotice, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(uploadNotice, i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(() => {
						uploadBtn.disabled = false;
					});
			});
		}

		// 3. Clear Stored Credentials
		if (clearBtn) {
			clearBtn.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmClear || 'Remove stored credentials?')) {
					return;
				}

				clearBtn.disabled = true;
				showNotice(uploadNotice, i18n.clearing || 'Removing...', '');

				postAjax('seo_web_clear_credentials')
					.then((res) => {
						if (res && res.success) {
							if (credSummary) credSummary.hidden = true;
							clearBtn.hidden = true;
							if (credBadge) {
								credBadge.textContent = 'Not Configured';
								credBadge.classList.remove('seo-web-badge--active');
								credBadge.classList.add('seo-web-badge--paused');
							}
							showNotice(uploadNotice, (res.data && res.data.message) || 'Removed.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : 'Action failed.';
							showNotice(uploadNotice, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(uploadNotice, i18n.requestFailed || 'Request failed.', 'error');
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
				showNotice(resultEl, i18n.testing || 'Testing...', '');

				const formData = new FormData();
				if (typeof extraDataFn === 'function') {
					extraDataFn(formData);
				}

				postAjax(action, formData)
					.then((res) => {
						if (res && res.success && res.data) {
							showNotice(resultEl, res.data.message || 'Success.', 'success');
						} else {
							const msg = res && res.data && res.data.message ? res.data.message : 'Connection failed.';
							showNotice(resultEl, msg, 'error');
						}
					})
					.catch(() => {
						showNotice(resultEl, i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(() => {
						btn.disabled = false;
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
	});
})();
