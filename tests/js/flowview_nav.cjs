/*
 * The navigation helpers of js/flowview_nav.js: which clicks and links are
 * followed through Cacti's ajax page loader, and that a page is loaded with
 * loadUrl() where Cacti has it (1.3) and with loadPageNoHeader() or
 * loadPage() where it does not (1.2).  Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

global.window   = global;
global.document = {location: ''};
global.$        = function() {};

const nav = require(path.join(__dirname, '..', '..', 'js', 'flowview_nav.js'));

function link(href, attrs) {
	const all = Object.assign({href: href}, attrs || {});

	return {
		getAttribute: (name) => (name in all ? all[name] : null),
		hasAttribute: (name) => name in all,
	};
}

// a plain click is followed, one opening a new tab or window is left to the browser
assert.strictEqual(nav.flowviewNavClick({button: 0}), true);

for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey', 'altKey']) {
	assert.strictEqual(nav.flowviewNavClick({button: 0, [modifier]: true}), false, modifier);
}

assert.strictEqual(nav.flowviewNavClick({button: 1}), false);

// only links within Cacti
assert.strictEqual(nav.flowviewNavLocal(link('flowview.php?action=dashboard')), true);
assert.strictEqual(nav.flowviewNavLocal(link('flowview_devices.php?action=edit&id=1&stream=192.0.2.1')), true);

for (const href of ['#', '#top', '', 'https://example.com/', 'mailto:a@example.com', 'javascript:void(0)']) {
	assert.strictEqual(nav.flowviewNavLocal(link(href)), false, href);
}

assert.strictEqual(nav.flowviewNavLocal(link(null)), false);
assert.strictEqual(nav.flowviewNavLocal(link('flowview.php', {target: '_blank'})), false);
assert.strictEqual(nav.flowviewNavLocal(link('flowview_schedules.php?action=download&id=1', {download: ''})), false);

// Cacti 1.3
let calls = [];

global.loadUrl = (options) => calls.push(options);

nav.flowviewLoadNoHeader('flowview.php?action=view&section=flows');
nav.flowviewLoadNoHeader('flowview.php', true);
nav.flowviewLoadPage('flowview_devices.php?action=edit&id=1');

assert.deepStrictEqual(calls, [
	{url: 'flowview.php?action=view&section=flows&header=false', loadType: 'noheader', force: false},
	{url: 'flowview.php?header=false', loadType: 'noheader', force: true},
	{url: 'flowview_devices.php?action=edit&id=1', loadType: 'loadPage'},
]);

// Cacti 1.2
delete global.loadUrl;
calls = [];

global.loadPageNoHeader = (...args) => calls.push(['noheader', ...args]);
global.loadPage         = (...args) => calls.push(['page', ...args]);

nav.flowviewLoadNoHeader('flowview.php?action=dashboard');
nav.flowviewLoadPage('flowview_devices.php');

assert.deepStrictEqual(calls, [
	['noheader', 'flowview.php?action=dashboard&header=false', false, false],
	['page', 'flowview_devices.php'],
]);

// without Cacti's loader the browser goes to the page
delete global.loadPageNoHeader;
delete global.loadPage;

nav.flowviewLoadPage('flowview_devices.php');

assert.strictEqual(document.location, 'flowview_devices.php');

console.log('flowview nav: all checks passed');
