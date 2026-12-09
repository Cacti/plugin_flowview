/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* FlowView Dashboard adapter for the shared card chrome (js/cards.js). The
 * CactiCards controller owns drag/keyboard reorder, the per-card tools and the
 * debounced layout save; this adapter maps those hooks to flowview.php's
 * dashboard endpoints and adds the add-card catalogue, the maximize dialog, an
 * auto-refresh interval and a manual refresh-all. */

/* The endpoint configuration of a grid, read from its data attributes. */
function flowviewDashCfg(grid) {
	return {
		page:          grid.dataset.page          || 'flowview.php',
		cardAction:    grid.dataset.cardAction    || 'dashboard_card',
		layoutAction:  grid.dataset.layoutAction  || 'dashboard_layout',
		refreshAction: grid.dataset.refreshAction || 'dashboard_refresh',
		reload:        grid.dataset.reload        || 'flowview.php?action=dashboard'
	};
}

/* Build a POST payload, adding the CSRF token. */
function flowviewDashPost(extra) {
	var data = {__csrf_magic: csrfMagicToken};

	for (var key in extra) {
		if (Object.prototype.hasOwnProperty.call(extra, key)) {
			data[key] = extra[key];
		}
	}

	return data;
}

/* Re-render the dashboard in place through Cacti's ajax page loader. Forced so
 * reloading the current URL (e.g. after changing the refresh interval) still
 * reloads. Cacti 1.3 loads with loadUrl() and deprecates loadPageNoHeader(),
 * which Cacti 1.2 has alone. */
function flowviewDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	if (typeof window.loadUrl === 'function') {
		window.loadUrl({url: url + sep + 'header=false', loadType: 'noheader', force: true});
	} else {
		loadPageNoHeader(url + sep + 'header=false', false, true);
	}
}

/* Show (or clear) a layout-save error in the toolbar's live-region status span
 * so a rejected save is not silently lost on the next reload. */
function flowviewDashShowSaveStatus(message) {
	var el = document.querySelector('.flowviewDashSaveStatus');

	if (!el) {
		return;
	}

	if (message) {
		el.textContent = message;
		el.removeAttribute('hidden');
	} else {
		el.textContent = '';
		el.setAttribute('hidden', 'hidden');
	}
}

/* Cacti's page timer reads the refreshPage, refreshMSeconds and refreshIsLogout
 * globals, and while a dashboard is shown with Refresh set they point at it.
 * Cacti's ajax navigation cancels every timer and interval (clearAllTimeouts())
 * and the next page's footer normally arms its own timer. If, once the grid has
 * left the screen without another dashboard grid taking its place, the globals
 * still point at this dashboard, put back the timer Cacti's footer arms without
 * a page refresh (data-core-timer), so the dashboard cannot be loaded over the
 * page shown now. A MutationObserver is used because, unlike a timer, it
 * survives that sweep, and runs after Cacti has swapped the page in. It watches
 * the whole body: page loads empty #main, but top-tab loads replace
 * #cactiContent, the parent of #main. */
function flowviewDashGuardPageTimer(grid, gridSelector, match) {
	var timer  = $(grid).data('coreTimer');
	var target = $('body').get(0);

	if (window.flowviewDashTimerGuard) {
		window.flowviewDashTimerGuard.disconnect();
		window.flowviewDashTimerGuard = null;
	}

	if (!timer || !target || typeof window.MutationObserver !== 'function') {
		return;
	}

	var observer = new MutationObserver(function() {
		if ($(grid).closest('body').length) {
			return;
		}

		observer.disconnect();

		if (window.flowviewDashTimerGuard === observer) {
			window.flowviewDashTimerGuard = null;
		}

		if ($(gridSelector).length || typeof window.refreshPage !== 'string' || !match.test(window.refreshPage)) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = timer.logout === true;
		window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');

		// Cacti's "never" timers (99999999 s) exceed what setTimeout() accepts and
		// would fire at once; setupPageTimeout() arms nothing while it is undefined.
		window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

		if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	});

	observer.observe(target, {childList: true, subtree: true});
	window.flowviewDashTimerGuard = observer;
}

/* Flag the collapsed expandable cards whose body really overflows its clipped
 * height, so dashboard.css shows the "Show more" bar only on those, and clip
 * such a body after its last whole table row, so no row is cut through or
 * covered. */
function flowviewDashMarkClipped(grid) {
	$(grid).find('.ccCardExpandable').each(function() {
		var card = $(this);
		var body = card.children('.ccCardBody');

		body.css({'max-height': '', 'padding-bottom': ''});

		var clipped = body.length > 0 && !card.hasClass('ccCardExpanded') && body.prop('scrollHeight') > body.prop('clientHeight') + 1;

		if (clipped) {
			var top    = body.get(0).getBoundingClientRect().top;
			var limit  = body.prop('clientHeight');
			var bottom = 0;

			body.find('tr').each(function() {
				var end = this.getBoundingClientRect().bottom - top;

				if (end <= limit && end > bottom) {
					bottom = end;
				}
			});

			// overflow shows in the padding, so the body ends at the row with none
			if (bottom > 0) {
				body.css({
					'padding-bottom': 0,
					'max-height': Math.floor(body.css('box-sizing') === 'border-box' ? bottom : bottom - (Number.parseFloat(body.css('padding-top')) || 0)) + 'px'
				});
			}
		}

		if (card.hasClass('flowviewDashClipped') !== clipped) {
			card.toggleClass('flowviewDashClipped', clipped);
		}
	});
}

/* Re-check the clipping when cards are added, refreshed, expanded or
 * collapsed, when a <details> in a card opens or closes, and when the window
 * is resized, at most once per frame. */
function flowviewDashWatchClipping(grid) {
	var queued   = false;
	var schedule = function() {
		if (queued) {
			return;
		}

		queued = true;

		(window.requestAnimationFrame || setTimeout)(function() {
			queued = false;
			flowviewDashMarkClipped(grid);
		});
	};

	flowviewDashMarkClipped(grid);

	if (typeof window.MutationObserver === 'function') {
		new MutationObserver(schedule).observe(grid, {childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'data-expanded', 'open']});
	}

	$(window).off('resize.flowviewDashClip').on('resize.flowviewDashClip', function() {
		if ($.contains(document.documentElement, grid)) {
			schedule();
		} else {
			$(window).off('resize.flowviewDashClip');
		}
	});
}

/* Wire the dashboard grid to the shared card chrome. */
function initFlowviewDashboard() {
	$(function() {
		var grid = document.getElementById('flowview_dashboard');

		if (!grid || !window.CactiCards) {
			return;
		}

		var cfg = flowviewDashCfg(grid);

		flowviewDashGuardPageTimer(grid, '#flowview_dashboard', /plugins\/flowview\/flowview\.php\?action=dashboard\b/);

		function catalogue() {
			return typeof flowviewDashCatalog !== 'undefined' ? flowviewDashCatalog : null;
		}

		function syncAddOptions() {
			var add = document.getElementById('flowview_dashboard_add');
			var cat = catalogue();

			if (!add || !cat) {
				return;
			}

			var present = {};

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (card.dataset.card) {
					present[card.dataset.card] = true;
				}
			});

			while (add.options.length > 1) {
				add.remove(1);
			}

			Object.keys(cat).forEach(function(key) {
				if (!present[key]) {
					var option = document.createElement('option');
					option.value = key;
					option.textContent = cat[key];
					add.appendChild(option);
				}
			});
		}

		function fetchCard(id, expanded, refresh) {
			return $.post(cfg.page, flowviewDashPost({action: cfg.cardAction, card: id, expanded: expanded ? '1' : '0', refresh: refresh ? '1' : '0'}), null, 'json').then(function(d) {
				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = document.getElementById('flowview_dashboard_dialog');

			if (!dialog) {
				return;
			}

			var title = card.querySelector('.ccTitle');
			var body  = card.querySelector('.ccCardBody');

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(1100, $(window).width() - 40),
				maxHeight: $(window).height() - 40,
				title: title ? title.textContent : ''
			});
		}

		var adapter = {
			addControl: 'flowview_dashboard_add',

			// the card's own refresh, which works out again what the poller kept for it
			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded, true);
			},

			onAddCard: function(id) {
				return fetchCard(id, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				state.order.forEach(function(id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(cfg.page, flowviewDashPost({
					action: cfg.layoutAction,
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(d) {
					flowviewDashShowSaveStatus(d && d.error ? d.error : '');
				});

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAddOptions();
		flowviewDashWatchClipping(grid);

		// links in the cards, also those of a card refreshed after Cacti bound its own links, load without a whole page;
		// a card maximized into the dialog is outside the grid, as jQuery UI moves the dialog to the body
		var followLink = function(event) {
			if (typeof window.flowviewLoadPage !== 'function' || !flowviewNavClick(event) || !flowviewNavLocal(this)) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			var dialog = $('#flowview_dashboard_dialog');

			if (dialog.length && dialog.dialog('instance')) {
				dialog.dialog('close');
			}

			flowviewLoadPage($(this).attr('href'));
		};

		$(grid).off('click.flowviewNav').on('click.flowviewNav', '.ccCardBody a[href]', followLink);
		$('#flowview_dashboard_dialog').off('click.flowviewNav').on('click.flowviewNav', '.ccDialogBody a[href]', followLink);

		// Cacti 1.2.x upgrades the Add card <select> to Select2, which emits a
		// jQuery 'change' but not the native event the shared controller listens
		// for. Forward the jQuery change to a native one (guarding re-entry and
		// the controller's own value reset) so choosing a card restores it on
		// both the bundled and the core controllers.
		var addSelect = document.getElementById('flowview_dashboard_add');
		if (addSelect && window.jQuery) {
			$(addSelect).on('change', function() {
				if (addSelect.__ccBridging || !addSelect.value) {
					return;
				}
				addSelect.__ccBridging = true;
				addSelect.dispatchEvent(new Event('change', {bubbles: true}));
				addSelect.__ccBridging = false;
			});
		}

		// Changing the interval persists the preference through a CSRF-protected
		// POST, then re-renders so Cacti's page refresh arms the new interval.
		var interval = document.getElementById('flowview_dashboard_refresh');
		if (interval) {
			$(interval).off('change.flowview').on('change.flowview', function() {
				$.post(cfg.page, flowviewDashPost({action: cfg.refreshAction, refresh: this.value}), null, 'json').always(function() {
					flowviewDashLoad(cfg.reload);
				});
			});
		}

		var refreshNow = document.getElementById('flowview_dashboard_refresh_now');
		if (refreshNow) {
			$(refreshNow).off('click.flowview').on('click.flowview', function() {
				var icon = this.querySelector('.fa, .fas');
				var cards = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
				var pending = cards.length;

				if (!pending) {
					return;
				}

				if (icon) {
					icon.classList.add('fa-spin');
				}

				cards.forEach(function(card) {
					var wasExpanded = card.classList.contains('ccCardExpanded');
					fetchCard(card.dataset.card, wasExpanded, true).then(function(html) {
						if (html && card.parentNode && window.CactiCards) {
							CactiCards.replaceCard(grid, adapter, card, html, wasExpanded);
						}
					}).always(function() {
						pending--;
						if (pending <= 0 && icon) {
							icon.classList.remove('fa-spin');
						}
					});
				});
			});
		}
	});
}

/* Lets the Node regression test (tests/js/page_timer_guard.cjs) load the guard. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {flowviewDashGuardPageTimer: flowviewDashGuardPageTimer, flowviewDashMarkClipped: flowviewDashMarkClipped};
}
