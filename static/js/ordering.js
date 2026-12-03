/**
 * Post Types: drag-and-drop ordering on an ordered post type's list screen.
 * Rows of #the-list are sortable by their handle; on drop, the page's ids in
 * their new order are saved over AJAX and the position numbers are refreshed.
 */
(function ($) {
	'use strict';
	var cfg = window.fwPtOrder;
	if (!cfg) { return; }

	$(function () {
		var $list = $('#the-list');
		if (!$list.length || $list.find('tr.no-items').length) { return; }

		var $status = $('<span class="fw-pt-order-status" role="status" aria-live="polite"></span>');
		// Next to the page title: some admin skins fold notices into a counter.
		var $anchor = $('.wrap .page-title-action').first();
		if ($anchor.length) { $anchor.after($status); } else { $('.wrap h1').first().after($status); }

		$('body').addClass('fw-pt-orderable');

		$list.sortable({
			items: '> tr',
			handle: '.fw-pt-handle',
			axis: 'y',
			cursor: 'grabbing',
			opacity: 0.9,
			placeholder: 'fw-pt-placeholder',
			helper: function (e, tr) {
				// Keep the cell widths while the row is lifted out of the table.
				var $orig = tr.children(), $help = tr.clone();
				$help.children().each(function (i) { $(this).width($orig.eq(i).width()); });
				return $help;
			},
			start: function (e, ui) {
				var h = ui.item.outerHeight();
				ui.placeholder.html('<td colspan="' + ui.item.children().length + '" style="height:' + h + 'px;padding:0"></td>');
			},
			update: function () {
				var ids = $list.children('tr').map(function () {
					return (this.id || '').replace('post-', '');
				}).get();

				$status.removeClass('is-error').text(cfg.saving);
				$list.sortable('disable');

				$.post(cfg.ajax, { action: cfg.action, nonce: cfg.nonce, post_type: cfg.postType, ids: ids })
					.done(function (res) {
						if (!res || !res.success) { throw new Error('save'); }
						$.each(res.data.numbers || {}, function (id, n) {
							$('#post-' + id + ' .fw-pt-pos').text(n);
						});
						// Re-stripe the rows.
						$list.children('tr').removeClass('alternate').filter(':even').addClass('alternate');
						$status.text(cfg.saved);
					})
					.fail(function () {
						$status.addClass('is-error').text(cfg.failed);
					})
					.always(function () {
						$list.sortable('enable');
					});
			}
		});
	});
})(jQuery);
