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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The details flyout of the Databases tabs, after the message details flyout
 * of the Syslog plugin: a click on a row opens a panel on the right edge with
 * the row's record from flowview_databases.php?action=database_details.  The
 * record comes from the registries, so every value is inserted as text.
 */

function flowviewParseColor(color) {
	var m = /rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+))?/.exec(color || '');

	if (!m || (m[4] !== undefined && +m[4] === 0)) {
		return null;
	}

	return [+m[1], +m[2], +m[3]];
}

function flowviewColorContrast(a, b) {
	var ca = flowviewParseColor(a);
	var cb = flowviewParseColor(b);

	if (!ca || !cb) {
		return Infinity;
	}

	function luminance(c) {
		return c.reduce(function(sum, v, i) {
			v /= 255;
			v = v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
			return sum + v * [0.2126, 0.7152, 0.0722][i];
		}, 0);
	}

	var la = luminance(ca);
	var lb = luminance(cb);

	return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

/**
 * The colors of the live Cacti theme, from a hidden jQuery UI widget, so the
 * flyout matches every theme.
 */
function flowviewThemeTokens() {
	var sample = $('<div class="ui-widget-content"><button class="ui-button ui-widget ui-state-default" type="button"></button></div>').hide().appendTo(document.body);
	var tokens = {
		'card':   sample.css('background-color'),
		'text':   sample.css('color'),
		'border': sample.css('border-top-color')
	};

	sample.remove();

	return tokens;
}

function flowviewApplyTheme(el) {
	var tokens = flowviewThemeTokens();

	Object.keys(tokens).forEach(function(key) {
		el.style.setProperty('--fv-flyout-' + key, tokens[key]);
	});

	// Sunrise leaves the page text black on its black page; use the theme's widget text instead.
	var pageBg = $('body').css('background-color');

	if (flowviewColorContrast($(el).css('color'), pageBg) < 3 && flowviewColorContrast(tokens.text, pageBg) >= 3) {
		$(el).css('color', tokens.text);
	}
}

/**
 * Opens the details flyout of the rows of a registry tab when one is clicked.
 *
 * @param {string} tab The tab, which names the registry table of the rows
 */
function flowviewDetailsInit(tab) {
	$(function() {
		// a flyout left on <body> by the previous page is stale now
		document.querySelectorAll('body > #flowview_details').forEach(function(stale) {
			stale.remove();
		});

		var pane = document.getElementById('flowview_details');

		if (!pane) {
			return;
		}

		// themes such as Midwinter lift parts of the page above #main, which would cover a flyout inside it
		document.body.append(pane);
		flowviewApplyTheme(pane);

		var body     = document.getElementById('flowview_details_body');
		var title    = document.getElementById('flowview_details_title');
		var subtitle = document.getElementById('flowview_details_subtitle');
		var copy     = document.getElementById('flowview_details_copy');
		var active   = null;
		var request  = 0;
		var record   = null;

		// start below Cacti's header and breadcrumb bar, so the navigation stays usable
		function place() {
			var anchor = document.getElementById('navigation_right') || document.getElementById('cactiPageHead');
			var top    = anchor ? anchor.getBoundingClientRect()[anchor.id === 'navigation_right' ? 'top' : 'bottom'] : 0;

			pane.style.setProperty('--fv-flyout-top', Math.max(0, Math.round(top)) + 'px');
		}

		function note(text) {
			var paragraph = document.createElement('p');

			paragraph.className   = 'flowviewFlyoutNote';
			paragraph.textContent = text;

			body.replaceChildren(paragraph);
		}

		function render(data) {
			title.textContent    = data.title || title.dataset.label;
			subtitle.textContent = data.subtitle || '';

			if (data.record && typeof data.record === 'object' && Object.keys(data.record).length) {
				record = data.record;
				copy.setAttribute('aria-disabled', 'false');
			}

			if (!Array.isArray(data.sections) || !data.sections.length) {
				note(data.error || pane.dataset.none);
				return;
			}

			body.replaceChildren();

			data.sections.forEach(function(item) {
				var section = document.createElement('section');
				var heading = document.createElement('h4');

				section.className   = 'flowviewFlyoutSection';
				heading.textContent = item.title;
				section.append(heading);

				if (Array.isArray(item.fields)) {
					var list = document.createElement('dl');

					item.fields.forEach(function(field) {
						var term  = document.createElement('dt');
						var value = document.createElement('dd');

						term.textContent  = field[0];
						value.textContent = field[1];
						list.append(term, value);
					});

					section.append(list);
				} else {
					var text = document.createElement('pre');

					text.className   = 'flowviewFlyoutText';
					text.textContent = item.text;
					section.append(text);
				}

				body.append(section);
			});
		}

		// aria-disabled, not disabled, so the tip still shows while the record loads
		function resetCopy() {
			record = null;
			copy.setAttribute('aria-disabled', 'true');
			copy.classList.remove('flowviewCopied');
			copy.title = copy.getAttribute('aria-label');
		}

		// the Clipboard API needs HTTPS, so a plain HTTP Cacti copies through a hidden text area
		function writeClipboard(text) {
			if (navigator.clipboard && window.isSecureContext) {
				return navigator.clipboard.writeText(text);
			}

			return new Promise(function(resolve, reject) {
				var area = document.createElement('textarea');

				area.value = text;
				area.setAttribute('readonly', '');
				area.style.position = 'fixed';
				area.style.opacity  = '0';
				pane.append(area);
				area.select();

				var copied = false;

				try {
					copied = document.execCommand('copy');
				} catch (e) {
					copied = false;
				}

				area.remove();
				copy.focus();

				if (copied) {
					resolve();
				} else {
					reject(new Error('The browser did not copy the text'));
				}
			});
		}

		function copyRecord() {
			if (!record) {
				return;
			}

			var shown = record;

			writeClipboard(JSON.stringify(record, null, 2)).then(function() {
				if (shown === record) {
					copy.classList.add('flowviewCopied');
					copy.title = copy.dataset.copied;
				}
			}, function() {
				if (shown === record) {
					copy.title = copy.dataset.failed;
				}
			});
		}

		function close() {
			request++;
			pane.hidden = true;
			resetCopy();

			if (active) {
				active.classList.remove('flowviewSelected');
				active.focus();
			}

			active = null;
		}

		function show(row) {
			var token = ++request;

			if (active) {
				active.classList.remove('flowviewSelected');
			}

			active = row;
			row.classList.add('flowviewSelected');

			place();
			resetCopy();
			title.textContent    = title.dataset.label;
			subtitle.textContent = '';
			note(pane.dataset.loading);
			pane.hidden = false;
			pane.focus({preventScroll: true});

			$.ajax({
				url: 'flowview_databases.php',
				type: 'GET',
				dataType: 'json',
				data: {action: 'database_details', tab: tab, id: row.id}
			}).done(function(data) {
				if (token === request) {
					render(data || {});
				}
			}).fail(function() {
				if (token === request) {
					note(pane.dataset.error);
				}
			});
		}

		title.dataset.label = title.textContent;

		document.querySelectorAll('#main tr[id^="line_"]').forEach(function(row) {
			row.classList.add('flowviewRowOpen');
			row.tabIndex = 0;
		});

		$(document).off('click.flowviewDetails keydown.flowviewDetails')
			.on('click.flowviewDetails', '#main tr.flowviewRowOpen', function(event) {
				if (event.target.closest('a, button, input, select, textarea')) {
					return;
				}

				show(this);
			})
			.on('keydown.flowviewDetails', '#main tr.flowviewRowOpen', function(event) {
				if (event.key === 'Enter') {
					show(this);
				}
			});

		document.getElementById('flowview_details_close').addEventListener('click', close);
		copy.addEventListener('click', copyRecord);

		pane.addEventListener('keydown', function(event) {
			if (event.key === 'Escape') {
				close();
			}
		});

		$(window).off('resize.flowviewDetails').on('resize.flowviewDetails', function() {
			if (!pane.hidden) {
				place();
			}
		});

		// Cacti's ajax navigation replaces #main but not <body>, so the flyout goes with its page
		$(document).off('ajaxComplete.flowviewDetails').on('ajaxComplete.flowviewDetails', function() {
			if (!document.querySelector('#main tr.flowviewRowOpen, #main #form_db_table, #main #form_routes')) {
				pane.remove();
				$(document).off('ajaxComplete.flowviewDetails click.flowviewDetails keydown.flowviewDetails');
				$(window).off('resize.flowviewDetails');
			}
		});
	});
}
