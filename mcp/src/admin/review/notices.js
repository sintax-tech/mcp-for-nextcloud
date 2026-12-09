/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the review notices unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void}
 */
(function (admin) {
	'use strict'

	admin.modules.review = admin.modules.review || {}
	/**
	 * Review notices of the admin page (templates/admin/review-notices.php): each one lists the policies an update or
	 * an app change touched, and stays until the administrator dismisses it through
	 * POST /apps/mcp/api/review-notices/{id}/dismiss. Dismissing changes no permission. Any notice rendered with the
	 * class mcp-review-notice and a data-notice-id works here, so another notice needs no script of its own.
	 * @param {object} context matrix request dependencies
	 * @return {void}
	 */
	admin.modules.review.notices = function (context) {
		for (const notice of context.root.querySelectorAll('.mcp-review-notice[data-notice-id]')) {
			const button = notice.querySelector('.mcp-review-dismiss')
			const status = notice.querySelector('.mcp-review-status')
			if (!button) continue
			button.addEventListener('click', async () => {
				button.disabled = true
				status.textContent = ''
				try {
					await context.api('POST', '/api/review-notices/' + encodeURIComponent(notice.dataset.noticeId) + '/dismiss')
					notice.remove()
				} catch (e) {
					status.textContent = t('mcp', 'Could not dismiss this notice. Try again.')
					button.disabled = false
				}
			})
		}
	}
})(window.OCA.Mcp.Admin)
