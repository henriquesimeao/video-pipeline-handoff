/*
 * No network for the `lottie` page (T22d, decision 107). A classic script, loaded BEFORE the module script that
 * imports dotLottie: the library (_vendor/dotlottie/index.js) carries CDN fallbacks for its WASM
 * (cdn.jsdelivr.net, unpkg.com) that it tries when the local file fails to load, and a render must never reach
 * them. It replaces fetch, XMLHttpRequest.open and WebAssembly.instantiateStreaming / compileStreaming with
 * versions that refuse any URL that is not of the page's own origin (or data: / blob:).
 *
 * A refused request is recorded in `window.__lottieNetworkGuard.hits` and reported to the listeners
 * (`guard.listen(fn)`; hits recorded earlier are replayed). The page turns a hit into a rejection of
 * `window.__hf.buildReady['lottie']`, so the render fails with a message naming the URL, instead of ending with an
 * empty stage. The file has no imports and no dependencies (tests/lottie.test.mjs runs it in `vm`).
 */
(function (root) {
  'use strict';

  var guard = { hits: [], listeners: [] };
  root.__lottieNetworkGuard = guard;

  function pageUrl() {
    return String((root.location && root.location.href) || '');
  }

  /** True for a URL of the page's own origin (same protocol and host), `data:` and `blob:`; false when it cannot be parsed. */
  function isLocal(input) {
    try {
      var text = typeof input === 'string' ? input : (input && typeof input.url === 'string' ? input.url : String(input));
      var page = new root.URL(pageUrl());
      var url = new root.URL(text, page.href);
      if (url.protocol === 'data:' || url.protocol === 'blob:') {
        return true;
      }

      return url.protocol === page.protocol && url.host === page.host;
    } catch (error) {
      return false;
    }
  }

  function describe(input) {
    try {
      return typeof input === 'string' ? input : (input && typeof input.url === 'string' ? input.url : String(input));
    } catch (error) {
      return '(unreadable URL)';
    }
  }

  function notify(listener, hit) {
    try {
      listener(hit);
    } catch (error) {
      // A listener that throws must not turn the refusal into something else.
    }
  }

  function refuse(api, input) {
    var hit = { api: api, url: describe(input) };
    guard.hits.push(hit);
    guard.listeners.slice().forEach(function (listener) {
      notify(listener, hit);
    });

    return new TypeError('network request blocked (' + api + ' ' + hit.url + '): the lottie page may only load files of its own folder');
  }

  guard.listen = function (listener) {
    guard.listeners.push(listener);
    guard.hits.slice().forEach(function (hit) {
      notify(listener, hit);
    });
  };

  if (typeof root.fetch === 'function') {
    var originalFetch = root.fetch;
    root.fetch = function (input, init) {
      if (!isLocal(input)) {
        return Promise.reject(refuse('fetch', input));
      }

      return originalFetch.call(root, input, init);
    };
  }

  if (root.XMLHttpRequest && root.XMLHttpRequest.prototype && typeof root.XMLHttpRequest.prototype.open === 'function') {
    var originalOpen = root.XMLHttpRequest.prototype.open;
    root.XMLHttpRequest.prototype.open = function (method, url) {
      if (!isLocal(url)) {
        throw refuse('XMLHttpRequest', url);
      }

      return originalOpen.apply(this, arguments);
    };
  }

  var wasm = root.WebAssembly;
  ['instantiateStreaming', 'compileStreaming'].forEach(function (name) {
    if (!wasm || typeof wasm[name] !== 'function') {
      return;
    }
    var original = wasm[name];
    wasm[name] = function (source) {
      var rest = Array.prototype.slice.call(arguments, 1);

      return Promise.resolve(source).then(function (response) {
        if (response && typeof response.url === 'string' && response.url !== '' && !isLocal(response.url)) {
          throw refuse('WebAssembly.' + name, response.url);
        }

        return original.apply(wasm, [response].concat(rest));
      });
    };
  });
})(typeof window !== 'undefined' ? window : globalThis);
