const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const ts = require('typescript');
const code = ts.transpileModule(fs.readFileSync('assets/src/admin/utils/apiFetch.ts', 'utf8'), {
  compilerOptions: { module: ts.ModuleKind.CommonJS },
}).outputText;
async function request(method, replies) {
  const calls = [], exports = {};
  vm.runInNewContext(code, {
    exports, console: { log() {} },
    require(name) {
      if (name === './constants') return { VARS: { restBase: 'https://example.invalid/', nonce: 'fixture-nonce', generalError: 'failed' } };
      if (name === './helpers') return { trailingSlashIt: (s) => s };
      throw new Error(name);
    },
    fetch(url, options) {
      calls.push({ url, ...options });
      const response = replies.shift();
      if (response instanceof Error) return Promise.reject(response);
      return Promise.resolve({ status: response, json: async () => ({ message: 'fixture' }) });
    },
  });
  try { await exports[method]('fixture', { branch: 'feature/example' }); } catch (_) {}
  return calls;
}
(async () => {
  let calls = await request('apiPut', [405, 200]);
  assert.deepStrictEqual(calls.map((c) => c.method), ['PUT', 'POST']);
  assert.equal(calls[1].headers['X-HTTP-Method-Override'], 'PUT');
  assert.equal(calls[1].headers['X-WP-Nonce'], 'fixture-nonce');
  assert.equal(calls[0].body, calls[1].body);
  calls = await request('apiDelete', [501, 200]);
  assert.deepStrictEqual(calls.map((c) => c.method), ['DELETE', 'POST']);
  assert.equal(calls[1].headers['X-HTTP-Method-Override'], 'DELETE');
  for (const status of [200, 400, 401, 403, 404, 409, 429, 500, new Error('network')]) {
    assert.equal((await request('apiPut', [status])).length, 1, 'Unexpected retry: ' + status);
  }
  assert.equal((await request('apiPut', [405, 405])).length, 2, 'Repeated fallback');
  assert.equal((await request('apiGet', [405])).length, 1, 'GET retried');
  assert.equal((await request('apiPost', [501])).length, 1, 'POST retried');
  console.log('HTTP method fallback, body/nonce preservation and no-retry checks passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
