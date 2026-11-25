import { VARS } from './constants';
import { trailingSlashIt } from './helpers';

export const apiGet = <T>(path: string): Promise<T> =>
  authFetch({ path, method: 'GET' });

export const apiPost = <T>(
  path: string,
  data: Record<string, any>
): Promise<T> => authFetch({ path, method: 'POST', body: data });

export const apiPut = <T>(
  path: string,
  data: Record<string, any>
): Promise<T> => authFetch({ path, method: 'PUT', body: data });

export const apiDelete = <T>(path: string): Promise<T> =>
  authFetch({ path, method: 'DELETE' });

export const pluginNamespace = trailingSlashIt(VARS.restPluginNamespace);

const authFetch = <T>({
  path,
  method,
  headers = {},
  body = {},
}: {
  path: string;
  method: 'GET' | 'POST' | 'PUT' | 'DELETE';
  headers?: Record<string, any>;
  body?: Record<string, any>;
}): Promise<T> =>
  new Promise((resolve, reject) => {
    const request = (override = false) =>
      fetch(VARS.restBase + path, {
        method: override ? 'POST' : method,
        ...(method === 'POST' || method === 'PUT'
          ? { body: JSON.stringify(body) }
          : {}),
        headers: {
          ...headers,
          ...(override ? { 'X-HTTP-Method-Override': method } : {}),
          'Content-Type': 'application/json',
          'X-WP-Nonce': VARS.nonce,
        },
      });

    request()
      .then((resp) => {
        // Retry only when the server explicitly rejects the HTTP method.
        if (
          (method === 'PUT' || method === 'DELETE') &&
          (resp.status === 405 || resp.status === 501)
        ) {
          return request(true);
        }
        return resp;
      })
      .then((resp) => Promise.all([resp, resp.json()]))
      .then(([resp, data]) =>
        resp.status < 300 ? resolve(data) : reject(data.message)
      )
      .catch((e) => {
        console.log(e);
        return reject(VARS.generalError);
      });
  });
