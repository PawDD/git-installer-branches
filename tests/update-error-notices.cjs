// Run the real components with isolated state and request doubles.
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const ts = require('typescript');
const ReactDOMServer = require('react-dom/server');
const RealReact = require('react');
function reactFixture() {
  const slots = []; let cursor = 0;
  return {
    reset: () => { cursor = 0; }, slots,
    React: {
      Fragment: 'Fragment', createElement: (type, props, ...children) => ({ type, props: props || {}, children }),
      useState(initial) {
        const i = cursor++;
        if (!(i in slots)) slots[i] = initial;
        return [slots[i], (value) => { slots[i] = typeof value === 'function' ? value(slots[i]) : value; }];
      },
      useRef: () => ({ current: null }), createContext: () => ({ Provider: 'Provider' }),
    },
  };
}
function load(path, modules, globals = {}) {
  const code = ts.transpileModule(fs.readFileSync(path, 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.React, esModuleInterop: true },
  }).outputText;
  const exports = {};
  vm.runInNewContext(code, { exports, require: (name) => {
    if (!(name in modules)) throw new Error('Unexpected dependency: ' + name);
    return modules[name];
  }, ...globals });
  return exports;
}
function flatten(node) {
  if (!node || typeof node !== 'object') return [];
  return [node, ...(Array.isArray(node) ? node : node.children || []).flatMap(flatten)];
}
async function failedUpdate(error, label) {
  const state = reactFixture(), toasts = [], requests = [];
  const modules = {
    react: state.React,
    '@wordpress/i18n': { __: (s) => s, sprintf: (format, value) => format.replace('%s', value) },
    '../../components/toast/toastContext': { useToast: () => ({ addToast: (toast) => toasts.push(toast) }) },
    '../../theme': { Button: 'Button', Icon: 'Icon', Notice: 'Notice', Tooltip: 'Tooltip', NOTICE_TYPES: { ERROR: 'error', SUCCESS: 'success' } },
    '../../utils/apiFetch': { apiGet: (path) => { requests.push(path); return Promise.reject(error); } },
    '../../utils/classnames': { __esModule: true, default: () => '' },
    '../../utils/constants': { VARS: { restPluginBase: '/rest/', restPluginNamespace: 'git-installer/v1', postupdateHooks: {} } },
    './RepositoryListView.css': { __esModule: true, default: {} },
    './log/RepositoryUpdateLog': { __esModule: true, default: 'Log' },
  };
  const component = load('assets/src/admin/pages/GitPackages/RepositoryListView.tsx', modules, { navigator: {}, window: {} }).default;
  const repository = { key: 'fixture', provider: 'github', name: 'Fixture', baseUrl: 'https://github.com/example/repo',
    version: '1.0', activeBranch: 'main', deployKey: 'fixture-key', branches: { main: {}, 'feature-example': {} },
    branchProfiles: ['main', 'feature-example'], branchVersions: { main: '2.0' } };
  const tree = component({ repository, setRepositories() {} });
  const button = flatten(tree).find((n) => n.type === 'Button' && n.children.includes(label));
  assert(button, 'Missing action: ' + label);
  button.props.onClick();
  await new Promise(setImmediate);
  assert.equal(toasts.length, 1);
  assert.equal(toasts[0].timeout, 10000);
  assert.equal(toasts[0].type, 'error');
  assert.equal(state.slots[1], null, 'Loading state not cleared');
  assert.equal(requests.length, 1, 'Error handling added requests');
  return toasts[0].message;
}
(async () => {
  const hostile = '<img src=x onerror="alert(1)">';
  assert.equal(await failedUpdate('Archive download failed', 'Update'), 'Update failed: Archive download failed');
  assert.equal(await failedUpdate(hostile, 'Switch'), 'Update failed: ' + hostile);
  for (const error of [undefined, null, {}, '   ']) {
    assert.equal(await failedUpdate(error, 'Update'), 'Update failed: An unexpected error occurred');
  }
  const state = reactFixture();
  const provider = load('assets/src/admin/components/toast/toastContext.tsx', {
    react: state.React, uuid: { v4: () => 'fixture-id' }, '../../theme': { Notice: 'Notice' },
    '../../utils/classnames': { __esModule: true, default: () => '' },
    './toastContext.css': { __esModule: true, default: {} },
  }, { window: { setTimeout() {} } }).ToastProvider;
  const first = provider({ children: null });
  first.props.value.addToast({ message: hostile, timeout: 10000 });
  state.reset();
  const nodes = flatten(provider({ children: null }));
  assert(!nodes.some((n) => n.props?.dangerouslySetInnerHTML), 'Toast still interprets HTML');
  const paragraph = nodes.find((n) => n.type === 'p');
  assert.equal(paragraph.children[0], hostile);
  const html = ReactDOMServer.renderToStaticMarkup(RealReact.createElement('p', null, paragraph.children[0]));
  assert(!html.includes('<img') && html.includes('&lt;img'), 'Hostile message not escaped');
  console.log('Detailed update/switch errors, 10-second notices, fallbacks and HTML escaping checks passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
