// Run with: node tests/admin-update-badge.cjs
// Execute the real page component with a small hook/DOM harness, without WordPress.
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const ts = require('typescript');
const source = ts.transpileModule(
  fs.readFileSync('assets/src/admin/pages/PageGitPackages.tsx', 'utf8'),
  { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.React, esModuleInterop: true } }
).outputText;

async function fixture(initial) {
  const slots = [], pending = [], requests = [], timers = [], cleanups = [];
  let cursor = 0;
  const changed = (a, b) => !a || a.length !== b.length || a.some((v, i) => v !== b[i]);
  const React = {
    createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
    useState(value) {
      const index = cursor++;
      if (!(index in slots)) slots[index] = value;
      return [slots[index], (value) => { slots[index] = typeof value === 'function' ? value(slots[index]) : value; }];
    },
    useRef(value) {
      const index = cursor++;
      if (!(index in slots)) slots[index] = { current: value };
      return slots[index];
    },
    useCallback(callback, deps) {
      const index = cursor++;
      if (!slots[index] || changed(slots[index].deps, deps)) slots[index] = { callback, deps };
      return slots[index].callback;
    },
    useEffect(callback, deps) {
      const index = cursor++;
      if (!slots[index] || changed(slots[index], deps)) pending.push(callback);
      slots[index] = deps;
    },
  };
  function element() {
    return {
      children: [], className: '', textContent: '',
      appendChild(child) { child.parent = this; this.children.push(child); },
      remove() { this.parent.children = this.parent.children.filter((child) => child !== this); },
      querySelector() { return this.children.find((child) => child.className.startsWith('update-plugins')); },
    };
  }
  const menu = element();
  menu.textContent = 'Git Installer';
  const modules = {
    react: React,
    '../theme': { NOTICE_TYPES: { ERROR: 'error' } },
    '@wordpress/i18n': { __: (s) => s, sprintf: (s) => s },
    '../settings': { settingsKeys: [], useSettingsForm: () => ({}) },
    '../utils/constants': { VARS: { gitPackages: initial, restPluginNamespace: '/shgi/v1' } },
    '../utils/apiFetch': { apiPost: () => new Promise((resolve) => requests.push(resolve)) },
    './GitPackages/RepositoryListView': { __esModule: true, default: 'RepositoryListView' },
  };
  const exports = {};
  vm.runInNewContext(source, {
    exports,
    setTimeout: (callback, delay) => { const timer = { callback, delay }; timers.push(timer); return timer; },
    clearTimeout: (timer) => { if (timer) timer.cancelled = true; },
    require: (name) => modules[name] || {},
    document: { querySelector: () => menu, createElement: element },
  });
  const render = () => {
    cursor = 0;
    const tree = exports.default();
    while (pending.length) { const cleanup = pending.shift()(); if (cleanup) cleanups.push(cleanup); }
    return tree;
  };
  const find = (node) => {
    if (!node || typeof node !== 'object') return null;
    if (node.type === 'RepositoryListView') return node;
    return (Array.isArray(node) ? node : node.children || []).map(find).find(Boolean);
  };
  return { render, menu, requests, find, timers, unmount: () => cleanups.forEach((cleanup) => cleanup()) };
}

(async () => {
  const repo = { key: 'repo', provider: 'github', activeBranch: 'main', version: '1.0', updateAvailable: true };
  const test = await fixture([repo]);
  let tree = test.render();
  assert.equal(test.menu.children[0].children[0].textContent, '1');
  const child = test.find(tree);
  child.props.setRepositories([{ ...repo, version: '2.0', updateAvailable: false }]);
  test.render();
  assert.equal(test.menu.children.length, 0, 'successful update removes badge immediately');
  test.requests.shift()([{ ...repo }]);
  await new Promise(setImmediate);
  tree = test.render();
  assert.equal(test.menu.children.length, 0, 'late refresh cannot restore obsolete badge');
  assert.equal(test.find(tree).props.repository.version, '2.0', 'late refresh cannot overwrite installed version');
  assert.equal(test.menu.textContent, 'Git Installer');

  const refresh = await fixture([{ ...repo, updateAvailable: false }]);
  refresh.render();
  refresh.requests.shift()([repo]);
  await new Promise(setImmediate);
  refresh.render();
  assert.equal(refresh.menu.children[0].children[0].textContent, '1', 'metadata response updates menu without navigation');
  assert.equal(refresh.timers[0].delay, 30000, 'refresh is rate limited');
  refresh.timers.shift().callback();
  assert.equal(refresh.requests.length, 1, 'open page checks again without reload');
  assert.equal(refresh.timers.length, 0, 'no overlapping refresh while request is pending');
  refresh.requests.shift()([]);
  await new Promise(setImmediate);
  refresh.find(refresh.render()).props.setRepositories([]);
  refresh.render();
  assert.equal(refresh.menu.children.length, 0, 'deleting repository removes badge');
  refresh.unmount();
  assert.equal(refresh.timers[0].cancelled, true, 'unmount cancels next refresh');
  console.log('11 admin badge checks passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
