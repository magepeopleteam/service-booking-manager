/**
 * Booking popup -> unified checkbox-tree picker.
 *
 * The old two-stage flow (category-selection.php cards -> service-selection.php
 * flat list with Add buttons) is left completely intact in the DOM -- it is
 * just hidden via CSS (see mpwpb-service-page-modern.css). This module reads
 * that already-rendered, already-correct markup once on load and relocates
 * (never clones) each real .mpwpb_service_item into a freshly built tree of
 * category/sub-category header rows, grouped by the item's own existing
 * data-category/data-sub-category attributes.
 *
 * Every relocated node keeps its real id/class/data attributes and hidden
 * mpwpb_service[]/mpwpb_service_qtt[] inputs, so the existing delegated click
 * handlers in mpwpb_registration.js (.mpwpb_service_button, .service_incQty/
 * .service_decQty, .mpwpb_service_button_remove) keep working completely
 * unchanged -- this file adds no new selection/cart/checkout logic, only
 * DOM layout + a live selected/total count display.
 */
(function ($) {
	'use strict';

	function relocateService($item, $target) {
		$item.appendTo($target).addClass('mpwpb-tree-service-row');
		// Move the real Add/checkbox button to the front of the row (before
		// the name) -- same button, same delegated click handler in
		// mpwpb_registration.js, just repositioned in the DOM so it reads
		// left-to-right as [checkbox] [name/duration] ... [price].
		var $flex = $item.find('> ._dFlex').first();
		var $btn = $item.find('> ._dFlex .mpwpb_service_button').first();
		if ($flex.length && $btn.length) {
			$flex.prepend($btn);
		}

		// Same "Tap to add" hint the sidebar preview tree's own unselected
		// rows show (category_selection_static.php's .mpwpb-tree-tap-hint) --
		// missing here until now, since this row's real markup never had
		// one. Visibility is driven entirely by CSS off this row's own
		// .mpActive class (mpwpb-service-page-modern.css), same mechanism
		// already toggling the qty-stepper next to it -- no JS state to
		// keep in sync.
		var $qtyBox = $item.find('.quantity-box').first();
		if ($qtyBox.length && !$qtyBox.find('.mpwpb-tree-tap-hint').length) {
			$('<span class="mpwpb-tree-tap-hint"></span>')
				.text((window.mpwpbBookingTreeI18n && mpwpbBookingTreeI18n.tapToAddTxt) || 'Tap to add')
				.appendTo($qtyBox);
		}

		// "View Details" used to expand its description inline via the
		// generic [data-collapse-target] mechanism (mp_global/assets/
		// mp_style/mpwpb_plugin_global.js) -- inside this compact row that
		// grew the row awkwardly and broke the list layout. Detach it from
		// that generic handler (remove the attribute it matches on) and,
		// rather than any click action, surface the same text as a small
		// CSS-driven tooltip on hover (mpwpb-service-page-modern.css,
		// .mpwpb-tree-view-details:hover::after) -- a real title attribute
		// was tried first but native tooltips are slow/inconsistent and
		// don't work at all on touch devices, so this reads the text off
		// data-tooltip via CSS attr() instead, fully within our control.
		var $trigger = $item.find('[data-collapse-target]').first();
		if ($trigger.length) {
			// Scoped to a direct child of $item (matching the real markup:
			// [data-collapse] always sits as $item's own last child, sibling
			// of ._dFlex) rather than a global [data-collapse="<id>"] lookup
			// -- more robust, and doesn't depend on the id string matching
			// correctly across the whole document.
			var $desc = $item.children('[data-collapse]').first();
			$trigger
				.removeAttr('data-collapse-target')
				.addClass('mpwpb-tree-view-details')
				.attr('data-tooltip', $desc.length ? $.trim($desc.text()) : '');
		}
	}

	// Reads the real per-category/sub-category icon class the admin picked
	// (rendered by category_selection.php as a <span class="ICON_CLASS
	// _mR_xs" ...> inside .mpwpd_bg_image_area, next to the item's name) off
	// the original, already-relocated DOM node -- falls back to the generic
	// folder/corner marker used everywhere else in the tree when no custom
	// icon was configured for that category/sub-category.
	function readConfiguredIcon($item) {
		var $icon = $item.find('.mpwpd_bg_image_area > span[class*="fa-"]').first();
		return $icon.length ? $icon.attr('class').replace(/\s*_mR_xs\s*/, '').trim() : '';
	}

	function buildRow(kind, name, iconClass) {
		var $wrap = $(
			'<div class="mpwpb-tree-' + (kind === 'cat' ? 'cat' : 'subcat') + '">' +
				'<div class="mpwpb-tree-row mpwpb-tree-' + (kind === 'cat' ? 'cat' : 'subcat') + '-row" data-tree-toggle>' +
					'<span class="mpwpb-tree-name"></span>' +
					'<span class="mpwpb-tree-count"></span>' +
					'<i class="fas fa-chevron-down mpwpb-tree-chevron"></i>' +
				'</div>' +
				'<div class="mpwpb-tree-children' + (kind === 'cat' ? '' : ' mpwpb-tree-children--sub') + '"></div>' +
			'</div>'
		);
		// Built via addClass (not string-interpolated into the markup above) so
		// an icon class read off admin-configured data can never break out of
		// an HTML attribute.
		var $icon = iconClass
			? $('<i class="mpwpb-tree-folder-icon"></i>').addClass(iconClass)
			: (kind === 'cat'
				? $('<i class="fas fa-folder mpwpb-tree-folder-icon"></i>')
				: $('<span class="mpwpb-tree-corner"></span>'));
		$wrap.find('> .mpwpb-tree-row').prepend($icon);
		$wrap.find('.mpwpb-tree-name').text(name);
		return $wrap;
	}

	function updateBranchCount($branch) {
		var $children = $branch.find('> .mpwpb-tree-children');
		var $items = $children.find('.mpwpb_service_item');
		var total = $items.length;
		var selected = $items.filter('.mpActive').length;
		$branch.find('> .mpwpb-tree-row .mpwpb-tree-count').text(selected > 0 ? (selected + ' / ' + total) : total);
	}

	function updateAllCounts($tree) {
		$tree.find('.mpwpb-tree-cat, .mpwpb-tree-subcat').each(function () {
			updateBranchCount($(this));
		});
	}

	function updateDecIcon($row) {
		var qty = parseInt($row.find('.inputIncDec').first().val(), 10) || 1;
		var $icon = $row.find('.service_decQty .fas').first();
		if (!$icon.length) {
			return;
		}
		$icon.toggleClass('fa-minus', qty > 1).toggleClass('fa-times', qty <= 1);
	}

	function updateAllDecIcons() {
		$('.mpwpb-tree-service-row').each(function () {
			updateDecIcon($(this));
		});
	}

	function updateSelectedFooter($registration) {
		var count = $registration.find('.mpwpb_service_item.mpActive').length;
		var $label = $registration.find('.mpwpb-tree-selected-label');
		if (!$label.length) {
			return;
		}
		if (count > 0) {
			$label.text(count + (count === 1 ? ' service selected' : ' services selected')).show();
		} else {
			$label.text('').hide();
		}
	}

	// Live "what you've picked" summary shown above the popup footer
	// (#mpwpb_selected_summary, static_registration.php) -- one row per
	// currently-selected main/extra service (name, qty if >1, price), read
	// straight off the real .mpwpb_service_item/.mpwpb_extra_service_item
	// elements (same .mpActive/.inputIncDec/._textTheme_min_100 this file
	// and mpwpb_registration.js already rely on elsewhere). Exposed on
	// window rather than kept module-scoped so mpwpb_price_calculation()
	// (mpwpb_registration.js, the single choke point every selection/qty
	// change already runs through) can call it without this file needing
	// to duplicate handlers for every one of those triggers.
	function escapeForSummary(str) {
		return $('<div>').text(str).html();
	}
	function appendSummaryRow($item) {
		var name = $.trim($item.find('h6').first().text());
		if (!name) {
			return '';
		}
		var qty = parseInt($item.find('.inputIncDec').first().val(), 10) || 1;
		var price = $item.find('._textTheme_min_100').first().html() || '';
		return '<div class="mpwpb-selected-summary-row">' +
			'<span class="mpwpb-selected-summary-check"><i class="fas fa-check"></i></span>' +
			'<span class="mpwpb-selected-summary-name">' + escapeForSummary(name) + '</span>' +
			'<span class="mpwpb-selected-summary-qty">&times;' + qty + '</span>' +
			'<span class="mpwpb-selected-summary-price">' + price + '</span>' +
			'</div>';
	}
	function mpwpb_summary_title_text() {
		return (window.mpwpbBookingTreeI18n && mpwpbBookingTreeI18n.yourSelectionTxt) || 'Your selection';
	}
	// Only 3 rows show by default -- beyond that the list can run long
	// enough to push the actual Continue/Checkout button out of view,
	// which reads as broken rather than just long. A "view N more" toggle
	// (mpwpb-selected-summary-more, handler below) reveals the rest inline
	// instead. Re-rendered on every call, so an already-expanded state is
	// read back off the DOM first and re-applied -- otherwise expanding it
	// would collapse right back on the next qty change/selection.
	window.updateSelectedSummary = function ($registration) {
		var $container = $registration.find('#mpwpb_selected_summary');
		if (!$container.length) {
			return;
		}
		var step = $registration.data('mpwpbStep') || 'service';
		var rowsList = [];
		$registration.find('.mpwpb_service_item.mpActive').each(function () {
			var row = appendSummaryRow($(this));
			if (row) {
				rowsList.push(row);
			}
		});
		// Keyed off the same [name="mpwpb_extra_service_type[]"] value
		// mpwpb_price_calculation() itself checks -- not .mpActive. This
		// function is called FROM mpwpb_price_calculation(), which for the
		// extra-service button is reached via a handler bound in
		// mpwpb_registration.js (loaded before this file), so it always runs
		// before this file's own click handler above sets .mpActive on the
		// item; reading .mpActive here would miss the row on every fresh add.
		$registration.find('.mpwpb_extra_service_item').each(function () {
			var $item = $(this);
			if ($item.find('[name="mpwpb_extra_service_type[]"]').val()) {
				var row = appendSummaryRow($item);
				if (row) {
					rowsList.push(row);
				}
			}
		});

		// On the Checkout step, the native (non-WooCommerce) billing form
		// already renders its own full booking recap (MPWPB_Native_Checkout::
		// render_booking_recap()) -- this footer widget would just duplicate it
		// there, so skip it for every native checkout (offline/Stripe/PayPal,
		// Pro or free), not only the Pro "custom" mode. Still shown on Checkout
		// for WooCommerce mode (no recap of its own), and on Service/Date & Time
		// either way -- now shown on Service too, above the Total/Continue row,
		// once at least one item is selected.
		var isNativeCheckoutStep = step === 'checkout' && typeof mpwpb_ajax !== 'undefined' && !mpwpb_ajax.is_wc_payment_mode;
		if (!rowsList.length || isNativeCheckoutStep) {
			$container.empty().hide();
			return;
		}

		var visibleLimit = 3;
		var wasExpanded = $container.find('.mpwpb-selected-summary-more').hasClass('is-open');
		var itemsHtml = rowsList.slice(0, visibleLimit).join('');
		var hiddenCount = rowsList.length - visibleLimit;
		if (hiddenCount > 0) {
			itemsHtml += '<div class="mpwpb-selected-summary-more' + (wasExpanded ? ' is-open' : '') + '">' +
				'<button type="button" class="mpwpb-selected-summary-more-btn" data-remaining="' + hiddenCount + '">' +
				(wasExpanded ? mpwpb_summary_less_text() : mpwpb_summary_more_text(hiddenCount)) +
				'</button>' +
				'<div class="mpwpb-selected-summary-more-rows"' + (wasExpanded ? '' : ' style="display:none"') + '>' +
				rowsList.slice(visibleLimit).join('') +
				'</div>' +
				'</div>';
		}
		var headerHtml = '<div class="mpwpb-selected-summary-header">' +
			'<span class="mpwpb-selected-summary-title">' + mpwpb_summary_title_text() + '</span>' +
			'<span class="mpwpb-selected-summary-count">' + rowsList.length + '</span>' +
			'</div>';
		$container.html(headerHtml + '<div class="mpwpb-selected-summary-items">' + itemsHtml + '</div>').show();
	};
	function mpwpb_summary_more_text(count) {
		return 'View ' + count + ' more <i class="fas fa-chevron-down"></i>';
	}
	function mpwpb_summary_less_text() {
		return 'Show less <i class="fas fa-chevron-up"></i>';
	}
	$(document).on('click', '.mpwpb-selected-summary-more-btn', function () {
		var $btn = $(this);
		var $more = $btn.closest('.mpwpb-selected-summary-more');
		var isOpen = $more.hasClass('is-open');
		$more.toggleClass('is-open', !isOpen);
		$more.find('.mpwpb-selected-summary-more-rows').slideToggle(200);
		$btn.html(isOpen ? mpwpb_summary_more_text(parseInt($btn.data('remaining'), 10) || 0) : mpwpb_summary_less_text());
	});

	function relabelContinueButton($registration) {
		var $btn = $registration.find('.mpwpb_service_next');
		if (!$btn.length || $btn.data('mpwpbRelabelled')) {
			return;
		}
		$btn.data('mpwpbRelabelled', true);
		var $textNode = $btn.contents().filter(function () {
			return this.nodeType === 3 && $.trim(this.data) !== '';
		}).first();
		if ($textNode.length) {
			$textNode[0].data = ' Continue to schedule ';
		}
		var $h3 = $btn.closest('.justifyBetween').find('h3').first();
		if ($h3.length && !$h3.find('.mpwpb-tree-selected-label').length) {
			$h3.prepend('<span class="mpwpb-tree-selected-label"></span>');
		}
	}

	// Splits the shared "Total : <amount>" markup (next_service.php,
	// next_date_time.php -- same templates the default template uses
	// unmodified) into a small uppercase "Total" label stacked above the
	// bold amount, matching the redesigned footer. Done here once on init
	// (like relabelContinueButton above) rather than in those shared PHP
	// templates, so the default template's inline "Total : <amount>" text
	// is untouched.
	function relabelTotalAmounts($registration) {
		var totalTxt = (window.mpwpbBookingTreeI18n && mpwpbBookingTreeI18n.totalLabelTxt) || 'Total';
		$registration.find('.next_service_area h3.alignCenter, .next_date_area h4.mpwpb-total').each(function () {
			var $h = $(this);
			if ($h.data('mpwpbTotalRelabelled')) {
				return;
			}
			$h.data('mpwpbTotalRelabelled', true);
			var $amount = $h.find('.mpwpb_total_bill').first();
			if (!$amount.length) {
				return;
			}
			$h.contents().filter(function () {
				return this.nodeType === 3;
			}).remove();
			$amount.before('<span class="mpwpb-footer-total-label">' + escapeForSummary(totalTxt) + '</span>');
		});
	}

	function initBookingTree($registration) {
		var $allServiceArea = $registration.find('.all_service_area').first();
		if (!$allServiceArea.length || $allServiceArea.data('mpwpbTreeInit')) {
			return;
		}
		$allServiceArea.data('mpwpbTreeInit', true);

		var $categoryArea = $allServiceArea.find('.mpwpb_category_area').first();
		var $serviceArea = $allServiceArea.find('.mpwpb_service_area').first();
		var $noCatArea = $allServiceArea.find('.mpwpb_without_cat_service_area').first();

		if (!$serviceArea.length) {
			return;
		}

		var $tree = $('<div class="mpwpb-service-tree mpwpb-booking-tree"></div>');
		var hasCategories = $categoryArea.length > 0 && $categoryArea.find('.mpwpb_category_item').length > 0;

		if (hasCategories) {
			$categoryArea.find('> .mpwpb_category_section').each(function () {
				var $section = $(this);
				var $catItem = $section.find('> .mpwpb_item_box.mpwpb_category_item').first();
				if (!$catItem.length) {
					return;
				}
				var catId = parseInt($catItem.data('category'), 10);
				var catName = $.trim($catItem.find('h6').first().text());

				var $catRow = buildRow('cat', catName, readConfiguredIcon($catItem));
				$catRow.addClass('is-open');
				var $catChildren = $catRow.find('> .mpwpb-tree-children');

				// This category's real subcategory ids (only the ones
				// actually nested under it in the DOM). A service's own
				// data-sub-category is checked against THIS list rather
				// than just "is it blank" -- some services were saved back
				// when their category had no subcategories yet, and the
				// old picker's markup renders their leftover raw sub_cat
				// (e.g. "0") as a non-empty data-sub-category that happens
				// to number-match a subcategory belonging to a DIFFERENT
				// category. Anything not one of this category's own real
				// subcategory ids is an own/direct service, not orphaned.
				var subIds = [];
				$section.find('.mpwpb_sub_category_area .mpwpb_item_box.mpwpb_sub_category_item').each(function () {
					var id = parseInt($(this).data('sub-category'), 10);
					if (!isNaN(id)) {
						subIds.push(id);
					}
				});

				$serviceArea.find('.mpwpb_service_item').filter(function () {
					var $svc = $(this);
					var svcCat = parseInt($svc.data('category'), 10);
					var svcSub = parseInt($svc.data('sub-category'), 10);
					return svcCat === catId && (isNaN(svcSub) || $.inArray(svcSub, subIds) === -1);
				}).each(function () {
					relocateService($(this), $catChildren);
				});

				$section.find('.mpwpb_sub_category_area .mpwpb_item_box.mpwpb_sub_category_item').each(function () {
					var $subItem = $(this);
					var subId = parseInt($subItem.data('sub-category'), 10);
					var subName = $.trim($subItem.find('h6').first().text());

					var $subRow = buildRow('sub', subName, readConfiguredIcon($subItem));
					var $subChildren = $subRow.find('> .mpwpb-tree-children');

					$serviceArea.find('.mpwpb_service_item').filter(function () {
						var $svc = $(this);
						return parseInt($svc.data('category'), 10) === catId && parseInt($svc.data('sub-category'), 10) === subId;
					}).each(function () {
						relocateService($(this), $subChildren);
					});

					// A subcategory with no services assigned to it is left
					// out entirely -- its parent category (and its own
					// direct services, if any) still display normally.
					if (!$subChildren.children('.mpwpb_service_item').length) {
						return;
					}
					$subRow.addClass('is-open');
					$catChildren.append($subRow);
					updateBranchCount($subRow);
				});

				// A category with no services anywhere in it (no direct
				// services and no non-empty subcategories) is left out too.
				if (!$catChildren.find('.mpwpb_service_item').length) {
					return;
				}
				$tree.append($catRow);
				updateBranchCount($catRow);
			});
		} else {
			$tree.addClass('mpwpb-service-tree--flat');
			$serviceArea.find('.mpwpb_service_item').each(function () {
				relocateService($(this), $tree);
			});
		}

		var $quickItems = $noCatArea.length ? $noCatArea.find('.mpwpb_service_item') : $();
		if ($quickItems.length) {
			var $quickWrap = $('<div class="mpwpb-tree-quick-options"></div>');
			$quickWrap.append('<div class="mpwpb-tree-quick-label">Quick options</div>');
			var $quickChildren = $('<div class="mpwpb-tree-children mpwpb-tree-children--quick"></div>');
			$quickItems.each(function () {
				relocateService($(this), $quickChildren);
			});
			$quickWrap.append($quickChildren);
			$tree.append($quickWrap);
		}

		var $header = $allServiceArea.find('.selection-header').first();
		if ($header.length) {
			$header.after($tree);
		} else {
			$allServiceArea.prepend($tree);
		}

		// Pre-select the first service by default so the tree (and the
		// sidebar tile it mirrors -- mpwpb-service-tree.js) never sits empty
		// on load; the tap-to-add hint still explains how to change it.
		// Skipped when a reorder link has its own services queued
		// (mpwpb_registration.js's reorder-prefill, which runs on a delay
		// after this and would otherwise end up stacked on top of this
		// default) or when something is already selected, e.g. a sticky
		// selection restored server-side after a validation error.
		var reorderPending = typeof mpwpbReorderPrefill !== 'undefined' && mpwpbReorderPrefill &&
			$.isArray(mpwpbReorderPrefill.service_keys) && mpwpbReorderPrefill.service_keys.length > 0;
		if (!reorderPending && !$tree.find('.mpwpb_service_item.mpActive').length) {
			$tree.find('.mpwpb_service_item').first().find('.mpwpb_service_button').first().trigger('click');
		}

		// Expand/collapse is handled by the existing document-delegated
		// handler in mpwpb-service-tree.js (matches any .mpwpb-service-tree
		// [data-tree-toggle], including this dynamically-built one) -- no
		// separate handler needed here, and adding one would double-toggle.

		relabelContinueButton($registration);
		relabelTotalAmounts($registration);
		updateAllCounts($tree);
		// Two-column layout (assets/frontend/mpwpb-service-page-modern.css,
		// .mpwpb-booking-tree.is-dense, gated separately there on viewport
		// width too) only once there are enough services to actually benefit
		// from splitting -- counted across every category combined, not
		// per-category, so e.g. two 5-service categories (10 total) still
		// qualifies even though neither one alone would.
		$tree.toggleClass('is-dense', $tree.find('.mpwpb-tree-service-row').length > 8);
		updateSelectedFooter($registration);
	}

	// Registered once at module scope (not per popup instance) since this is
	// document-delegated and matches any relocated row regardless of when
	// it was built. The cart-summary panel (and its own .mpwpb_service_
	// button_remove) is hidden entirely now -- unchecking the box here is
	// the only remove path, and it's the same button/handler as adding.
	$(document).on('click', '.mpwpb-booking-tree .mpwpb_service_button', function () {
		var $tree = $(this).closest('.mpwpb-service-tree');
		if ($tree.length) {
			updateAllCounts($tree);
		}
		updateSelectedFooter($(this).closest('div.mpwpb_registration'));
		updateDecIcon($(this).closest('.mpwpb-tree-service-row'));
	});

	// The minus button reads as a "remove from selection" action once qty is
	// already at 1 (its icon switches to a cross via updateDecIcon) --
	// decrementing further doesn't make sense while still selected, so
	// instead it deselects the service the same way unchecking it would.
	// Read BEFORE the real .service_decQty handler (mpwpb_registration.js)
	// runs its own clamp-at-min logic; that handler still fires too, but is
	// a harmless no-op here since the row is about to be deselected anyway.
	$(document).on('click', '.mpwpb-tree-service-row .service_decQty', function () {
		var $row = $(this).closest('.mpwpb-tree-service-row');
		var qty = parseInt($row.find('.inputIncDec').first().val(), 10) || 1;
		if (qty <= 1) {
			$row.find('.mpwpb_service_button').trigger('click');
		}
	});

	$(document).on('click', '.mpwpb-tree-service-row .service_incQty, .mpwpb-tree-service-row .service_decQty', function () {
		updateDecIcon($(this).closest('.mpwpb-tree-service-row'));
	});

	// Clicking anywhere on a relocated service row (name, duration, price)
	// selects/deselects it, same as clicking the checkbox -- except over the
	// checkbox itself (already handles its own click), the qty stepper, or
	// the "View Details" toggle, which must keep their own behavior.
	$(document).on('click', '.mpwpb-tree-service-row', function (e) {
		var $target = $(e.target);
		if ($target.closest('.mpwpb_service_button').length ||
			$target.closest('.quantity-box').length ||
			$target.closest('.mpwpb-tree-view-details').length) {
			return;
		}
		$(this).find('.mpwpb_service_button').first().trigger('click');
	});

	function initExtraServiceDetails($registration) {
		// extra_services.php's own "View Details" trigger has the exact same
		// inline-expand-breaks-the-row problem the main list had, fixed the
		// same way: hover tooltip instead (CSS hides .service-details and
		// renders .mpwpb-tree-view-details:hover::after -- shared with the
		// main list). [data-read] is required in the selector because the
		// "Add" button in this section ALSO carries a (unrelated)
		// data-collapse-target, used to reveal its own qty stepper -- only
		// the real "View Details" trigger carries data-read too.
		$registration.find('.mpwpb_extra_service_item [data-collapse-target][data-read]').each(function () {
			var $trigger = $(this);
			if ($trigger.hasClass('mpwpb-tree-view-details')) {
				return;
			}
			var $desc = $trigger.closest('.mpwpb_extra_service_item').find('> .service-details[data-collapse]').first();
			$trigger
				.removeAttr('data-collapse-target')
				.addClass('mpwpb-tree-view-details')
				.attr('data-tooltip', $desc.length ? $.trim($desc.text()) : '');
		});
	}

	// Extra Features rows get the same click-anywhere-to-select + moved-to-
	// front Add button treatment as the main tree rows above (relocateService()
	// / the row click handler further up this file). The real
	// .mpwpb_ex_service_button is only relocated, never cloned -- its existing
	// delegated click handlers (mpwpb_price_calculation's generic data-
	// collapse-target/data-add-class handling in mp_global/assets/mp_style/
	// mpwpb_plugin_global.js) keep working unchanged.
	function relocateExtraServiceButton($item) {
		var $flex = $item.find('> .dFlex').first();
		var $btn = $item.find('.mpwpb_ex_service_button').first();
		if ($flex.length && $btn.length) {
			$flex.prepend($btn);
		}
	}

	function initExtraServiceLayout($registration) {
		$registration.find('.mpwpb_extra_service_item').each(function () {
			relocateExtraServiceButton($(this));
		});
	}

	// Live "N added · +<total>" chip next to the section's own "Choose Extra
	// Features (Optional)" heading (extra_services.php, shared with the
	// default template -- left untouched; only this chip is appended next to
	// it, same as relabelContinueButton()/relabelTotalAmounts() do for the
	// shared next_service.php/next_date_time.php markup). Wrapping the real
	// h5 rather than replacing it keeps its translated text intact.
	function initExtraServiceSummary($registration) {
		var $area = $registration.find('.mpwpb_extra_service_area').first();
		var $h5 = $area.find('> h5').first();
		if (!$h5.length || $h5.data('mpwpbSummaryInit')) {
			return;
		}
		$h5.data('mpwpbSummaryInit', true);
		$h5.wrap('<div class="mpwpb-extra-summary-header"></div>');
		$h5.after('<span class="mpwpb-extra-summary-chip"></span>');
	}

	window.updateExtraServiceSummary = function ($registration) {
		var $chip = $registration.find('.mpwpb-extra-summary-chip');
		if (!$chip.length) {
			return;
		}
		var count = 0;
		var total = 0;
		var currency = '';
		$registration.find('.mpwpb_extra_service_item').each(function () {
			var $item = $(this);
			if (!$item.find('[name="mpwpb_extra_service_type[]"]').val()) {
				return;
			}
			count++;
			var $qtyInput = $item.find('.inputIncDec').first();
			var qty = parseInt($qtyInput.val(), 10) || 1;
			var price = parseFloat($qtyInput.data('price')) || 0;
			total += qty * price;
			if (!currency) {
				currency = $item.find('.woocommerce-Price-currencySymbol').first().text();
			}
		});
		if (!count) {
			$chip.text('').hide();
			return;
		}
		var addedTxt = (window.mpwpbBookingTreeI18n && mpwpbBookingTreeI18n.addedTxt) || 'added';
		$chip.text(count + ' ' + addedTxt + ' · +' + total.toFixed(2) + currency).show();
	};

	// .mpwpb_extra_service_item never got an "active" class of its own from
	// any existing handler -- only its button does (.mActive, via the
	// generic data-add-class mechanism above) -- so this mirrors that onto
	// the item as .mpActive, the same way the real .mpwpb_service_button
	// click handler in mpwpb_registration.js already does for
	// .mpwpb_service_item. Bound after mp_global's/mpwpb_registration.js's
	// own delegated handlers run (this script loads later), so the button's
	// .mActive class already reflects the new state by the time this reads it.
	$(document).on('click', '.mpwpb_extra_service_item .mpwpb_ex_service_button', function () {
		$(this).closest('.mpwpb_extra_service_item').toggleClass('mpActive', $(this).hasClass('mActive'));
	});

	// Clicking anywhere on an extra-service row (name, price) selects/
	// deselects it, same as clicking its Add button -- except over the
	// button itself, the qty stepper, or the "View Details" tooltip trigger,
	// which must keep their own behavior (identical exclusions to the main
	// tree row's click handler above).
	$(document).on('click', '.mpwpb_extra_service_item', function (e) {
		var $target = $(e.target);
		if ($target.closest('.mpwpb_ex_service_button').length ||
			$target.closest('.quantity-box').length ||
			$target.closest('.mpwpb-tree-view-details').length) {
			return;
		}
		$(this).find('.mpwpb_ex_service_button').first().trigger('click');
	});

	// Date grid (.mpwpb-date-grid, static template only -- see
	// date_time_select.php) shows 8 dates at a time (2 rows x 4 columns)
	// instead of the old single-row sliding carousel. The header's real
	// .prev/.next arrows (carousel_indicator.php) are reused as page
	// controls rather than owlCarousel's slide-by-one -- mpwpb_active_
	// carousel() in mpwpb.js still runs and binds its own click handlers
	// to the same .prev/.next too, but since it only ever finds/triggers
	// .owl-next/.owl-prev (which no longer exist once owlCarousel itself
	// is skipped), that's a harmless no-op alongside this.
	function initDateGridPagination($registration) {
		var pageSize = 8;
		$registration.find('.mpwpb-date-grid').each(function () {
			var $grid = $(this);
			if ($grid.data('mpwpbPaginated')) {
				return;
			}
			$grid.data('mpwpbPaginated', true);

			var $items = $grid.children('.mpwpb_date_time_line');
			var pageCount = Math.ceil($items.length / pageSize);
			var currentPage = 0;
			var $nav = $grid.closest('.mpwpb_date_carousel').find('#mpwpb_carousel_area').first();

			function renderPage() {
				$items.hide();
				$items.slice(currentPage * pageSize, currentPage * pageSize + pageSize).show();
				$nav.toggle(pageCount > 1);
				$nav.find('.prev').toggleClass('mpDisabled', currentPage === 0);
				$nav.find('.next').toggleClass('mpDisabled', currentPage >= pageCount - 1);
			}

			$nav.on('click', '.prev', function () {
				if (currentPage > 0) {
					currentPage--;
					renderPage();
				}
			});
			$nav.on('click', '.next', function () {
				if (currentPage < pageCount - 1) {
					currentPage++;
					renderPage();
				}
			});

			renderPage();
		});
	}

	// Full-calendar layout (.mpwpb-date-calendar, "Date Picker Layout" =
	// Full Calendar). display_booking_date() renders every month the booking
	// window touches as its own .mpwpb-date-calendar-month grid; this shows
	// one at a time and repurposes the header's .prev/.next arrows to step
	// whole months instead of a handful of days. A 90-day window is 3-4
	// arrow clicks end to end rather than a dozen, and the month name is
	// always on screen.
	function initDateCalendarPagination($registration) {
		$registration.find('.mpwpb-date-calendar').each(function () {
			var $calendar = $(this);
			if ($calendar.data('mpwpbCalendarPaged')) {
				return;
			}
			$calendar.data('mpwpbCalendarPaged', true);

			var $months = $calendar.children('.mpwpb-date-calendar-month');
			if (!$months.length) {
				return;
			}
			// Open on the month holding the pre-selected date, not always the
			// first one -- the default active date is the first one that still
			// has free slots, which can be in a later month.
			var current = $months.index($months.filter(function () {
				return $(this).find('.mpwpb_get_date_selected').length > 0;
			}).first());
			if (current < 0) {
				current = 0;
			}
			var $nav = $calendar.closest('.mpwpb_date_carousel').find('#mpwpb_carousel_area').first();

			function renderMonth() {
				$months.hide().eq(current).show();
				$nav.toggle($months.length > 1);
				$nav.find('.prev').toggleClass('mpDisabled', current === 0);
				$nav.find('.next').toggleClass('mpDisabled', current >= $months.length - 1);
			}

			$nav.on('click', '.prev', function () {
				if (current > 0) {
					current--;
					renderMonth();
				}
			});
			$nav.on('click', '.next', function () {
				if (current < $months.length - 1) {
					current++;
					renderMonth();
				}
			});

			// Picking a date in another month (recurring booking, or any code
			// that moves the selection) should bring that month into view.
			$calendar.on('click', '.mpwpb_get_date', function () {
				var index = $months.index($(this).closest('.mpwpb-date-calendar-month'));
				if (index > -1 && index !== current) {
					current = index;
					renderMonth();
				}
			});

			renderMonth();
		});
	}

	// "Proceed to Checkout" is forced always-visible via CSS (see
	// mpwpb-service-page-modern.css) instead of the plain display:none/
	// fadeIn toggling mpwpb_registration.js and mpwpb_recurring_booking.js
	// already do -- this just tracks whether a date/time is actually
	// selected yet and toggles a class controlling its greyed-out vs solid
	// look. The real click validation (its own data-alert) is untouched.
	function updateCheckoutReadyState($registration) {
		var date = $registration.find('[name="mpwpb_date"]').val();
		$registration.find('#mpwpb_date_time_next_btn_id').toggleClass('mpwpb-cta-ready', !!date);
	}

	$(document).on('change', 'div.mpwpb_registration [name="mpwpb_date"]', function () {
		updateCheckoutReadyState($(this).closest('div.mpwpb_registration'));
	});

	// Safety net for the rare case this popup is opened (mpwpb_plugin_global.js)
	// before the $(function(){...}) below has run -- initBookingTree() is
	// idempotent (guarded by the .all_service_area's own mpwpbTreeInit data
	// flag), so calling it again once document-ready does fire is a no-op.
	// Scoped to initBookingTree only (not the extra-service/date-pagination
	// inits below, which aren't guarded the same way) since that's the piece
	// whose absence produces the reported blank services step.
	$(document).on('mpwpb:popup-opened', function (e, $popup) {
		$popup.find('div.mpwpb_registration').each(function () {
			initBookingTree($(this));
		});
	});

	$(function () {
		$('div.mpwpb_registration').each(function () {
			initBookingTree($(this));
			initExtraServiceDetails($(this));
			initExtraServiceLayout($(this));
			initExtraServiceSummary($(this));
			updateExtraServiceSummary($(this));
			initDateGridPagination($(this));
			initDateCalendarPagination($(this));
			updateCheckoutReadyState($(this));
		});
	});

})(jQuery);
