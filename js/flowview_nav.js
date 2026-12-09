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

/* Navigation between the FlowView pages through Cacti's ajax page loader, so
 * moving between the Dashboard, Flow Reports and Application Usage, or from a
 * Dashboard card to the page it links to, never reloads the whole page.
 * Cacti 1.3 loads pages with loadUrl() and deprecates loadPageNoHeader() and
 * loadPage(), which Cacti 1.2 has alone. */

/* Whether a click is one to follow here: not one opening a new tab or window. */
function flowviewNavClick(event) {
	return !(event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || (event.button !== undefined && event.button !== 0));
}

/* Load a page of the same script into #main, without its header. */
function flowviewLoadNoHeader(href, force) {
	var url = href + (href.indexOf('?') === -1 ? '?' : '&') + 'header=false';

	if (typeof window.loadUrl === 'function') {
		window.loadUrl({url: url, loadType: 'noheader', force: force === true});
	} else if (typeof window.loadPageNoHeader === 'function') {
		window.loadPageNoHeader(url, false, force === true);
	} else {
		document.location = href;
	}
}

/* Load another page, as Cacti's own links do. */
function flowviewLoadPage(href) {
	if (typeof window.loadUrl === 'function') {
		window.loadUrl({url: href, loadType: 'loadPage'});
	} else if (typeof window.loadPage === 'function') {
		window.loadPage(href);
	} else {
		document.location = href;
	}
}

/* A link to follow here: within Cacti, not an anchor and not for a new window. */
function flowviewNavLocal(link) {
	var href = link.getAttribute('href');

	return href !== null && href !== '' && href.charAt(0) !== '#' && !/^[a-z][a-z0-9+.-]*:/i.test(href) && link.getAttribute('target') !== '_blank' && !link.hasAttribute('download');
}

/* The FlowView section tabs. */
function flowviewNavSections() {
	$('#fv_section_tabs').off('click.flowviewNav').on('click.flowviewNav', 'a', function(event) {
		if (!flowviewNavClick(event) || !flowviewNavLocal(this)) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		flowviewLoadNoHeader($(this).attr('href'));
	});
}

$(function() {
	flowviewNavSections();
});

/* Lets the Node tests load the helpers. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {flowviewNavClick: flowviewNavClick, flowviewNavLocal: flowviewNavLocal, flowviewLoadNoHeader: flowviewLoadNoHeader, flowviewLoadPage: flowviewLoadPage};
}
