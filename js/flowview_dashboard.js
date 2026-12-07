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
 * reloads. */
function flowviewDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	loadPageNoHeader(url + sep + 'header=false', false, true);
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
 * globals, which outlive its ajax navigation. While the Dashboard is shown
 * with Refresh set they point at it; once it has left the screen, put them
 * back to Cacti's default, log out after the session lifetime, so the timer
 * cannot load the Dashboard over whichever page is shown now. */
function flowviewDashGuardPageTimer(grid) {
	var seconds = parseInt($(grid).attr('data-session-timeout'), 10) || 1440;

	if (window.flowviewDashTimerGuard) {
		clearInterval(window.flowviewDashTimerGuard);
	}

	window.flowviewDashTimerGuard = setInterval(function() {
		if ($('#flowview_dashboard').length) {
			return;
		}

		clearInterval(window.flowviewDashTimerGuard);
		window.flowviewDashTimerGuard = null;

		if (typeof window.refreshPage !== 'string' || window.refreshPage.indexOf('plugins/flowview/flowview.php?action=dashboard') === -1) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = true;
		window.refreshPage     = (window.urlPath || '/') + 'logout.php?action=timeout';
		window.refreshMSeconds = seconds * 1000;

		if (typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	}, 500);
}

/* Wire the dashboard grid to the shared card chrome. */
function initFlowviewDashboard() {
	$(function() {
		var grid = document.getElementById('flowview_dashboard');

		if (!grid || !window.CactiCards) {
			return;
		}

		var cfg = flowviewDashCfg(grid);

		flowviewDashGuardPageTimer(grid);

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

		function fetchCard(id, expanded) {
			return $.post(cfg.page, flowviewDashPost({action: cfg.cardAction, card: id, expanded: expanded ? '1' : '0'}), null, 'json').then(function(d) {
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

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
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
					fetchCard(card.dataset.card, wasExpanded).then(function(html) {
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
