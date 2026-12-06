/*
 * Runtime guard of `generated_animation` pages (decision 110, T24b/T24c/T24e; generalised from lottie/landscape/lottie-guard.js).
 * A classic script, right after the Content-Security-Policy meta in <head>, so it runs before any script of the page.
 * The page is written by Claude: the static shape rules (lib/generated.mjs), the CSP and this guard keep it on files of
 * its own folder. All three are defence in depth; the container's network isolation (decision 111) is the boundary.
 *
 * Network: refused unless same-origin (or data: / blob:) — fetch, fetchLater, XMLHttpRequest.open,
 * WebAssembly.instantiateStreaming / compileStreaming, WebSocket (ws/wss of the page's host only), EventSource,
 * WebTransport, Navigator.prototype.sendBeacon. The wrapped constructors replace the originals also as
 * `<Original>.prototype.constructor` (T24e). URLs resolve against document.baseURI; any <base> element makes every URL
 * foreign. A MutationObserver removes URL attributes (src, href, srcset, poster, data, …) of another origin, and
 * `target`/`formtarget` attributes, from elements added to or changed in the document. `import()` cannot be wrapped
 * (it is syntax): the CSP (`script-src 'self'`) blocks a module of another origin, and a `securitypolicyviolation`
 * event (any CSP block) counts as a hit too.
 *
 * Navigation, other documents, workers, WebRTC, storage (T24c H2, M1; T24e M-C, M-D): a `navigate` listener cancels and
 * reports any navigation (location, links, forms, meta refresh); window.open, document.open (its 3-argument form opens
 * a window), form submit/requestSubmit, anchor/area click, HTMLElement.prototype.click, dispatchEvent of a `click` or
 * `auxclick` event (the type is read through the Event.prototype getter captured at load, T24g M1),
 * `target`/`formtarget` set by attribute or property, RTCPeerConnection, webkitRTCPeerConnection, Worker,
 * SharedWorker, XSLTProcessor, navigator.serviceWorker.register and document.write report and throw; indexedDB,
 * caches, localStorage, sessionStorage, navigator.storage and navigator.storageBuckets report and give undefined
 * wherever this Chrome defines them (the window itself, Navigator.prototype; found by walking the prototype chain),
 * and the StorageManager, StorageBucketManager, StorageBucket, IDBFactory and CacheStorage methods report and reject.
 * Elements that embed a document, change the base URL, preconnect, refresh or submit (base,
 * iframe, frame, frameset, object, embed, portal, link, meta, form) cannot be created (createElement, createElementNS,
 * DOMImplementation.createDocument, innerHTML, outerHTML, insertAdjacentHTML, setHTMLUnsafe, createContextualFragment,
 * DOMParser, Document.parseHTMLUnsafe, document.execCommand insertHTML/insertText) and are removed if they appear
 * anyway (meta only with http-equiv); the contentWindow and contentDocument getters of iframe, frame and object
 * elements report and throw (T24g M2). A popup opened anyway
 * cannot be seen by the service (the HyperFrames CLI does not report new browser targets); the stubs above, the
 * navigation listener and the network isolation are what stops one.
 *
 * T24g M2: the MutationObserver, the hit list and the listeners live in the guard's closure. `window.__networkGuard`
 * is a frozen, read-only handle (`hits` returns a copy, `isLocal`, `listen`); it exposes no observer.
 * Every check here is defence in depth. A page that computes names at run time (`window['loc' + 'ation']`) or
 * patches the built-ins the guard itself uses can still get around some of them; the boundary is the container's
 * network isolation (decision 111), the deadline and the temp-size limit (README, "Accepted risk").
 *
 * Page shape at run time (T24c H1): guard.js must be a script of <head> right after the CSP meta with the exact policy;
 * the only elements before that meta may be the ones HyperFrames injects into every page (its meta, and scripts/styles
 * carrying its markers). HyperFrames puts them right after `<head>` (it finds `<head` with a tokenizer that skips
 * comments, raw text and quoted attribute values). The page cannot author anything there: the static prefix rule
 * allows only whitespace between `<head>` and the CSP meta, and `<html>` attributes cannot hold markup (T24e H-A).
 * Otherwise the guard reports and throws (the job fails).
 *
 * Every hit is recorded (`window.__networkGuard.hits`, a copy), reported to listeners (`guard.listen(fn)`; earlier hits are
 * replayed) and logged with the console.error bound at load (`[network-guard] … blocked (…)`), so a page that replaces
 * console.error cannot hide it; the CSP violation listener is the first one, on window, in the capture phase. The render
 * service fails a job whose page logged an error. The file has no imports and no dependencies (tests/generated.test.mjs
 * runs it in `vm`).
 */
(function (root) {
  'use strict';

  var POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:";
  var document = root.document;
  var console = root.console;
  var log = console && typeof console.error === 'function' ? Function.prototype.bind.call(console.error, console) : function () {};
  var self = document ? document.currentScript : null;
  // T24g M2: hits, listeners and the observer live in this closure; the page gets a frozen, read-only handle.
  var hits = [];
  var listeners = [];
  var guard = null;

  var NETWORK = ['network request', 'a generated page may only load files of its own folder'];
  var NAVIGATION = ['navigation', 'a generated page may not navigate or open windows'];
  var EMBED = ['element', 'a generated page may not embed documents, preconnect, refresh or change its base URL'];
  var API = ['API', 'a generated page may not start workers, use WebRTC or run XSLT'];
  var STORAGE = ['storage', 'a generated page may not use browser storage'];
  var SHAPE = ['page', 'the Content-Security-Policy meta and guard.js must open <head> (see the generated_animation README)'];

  /** Refused element names at run time (lower case). */
  var REFUSED = ['base', 'iframe', 'frame', 'frameset', 'object', 'embed', 'portal', 'link', 'meta', 'form'];
  var REFUSED_MARKUP = /<\s*(base|iframe|frame|frameset|object|embed|portal|link|meta|form)(?=[\s/>]|$)/i;
  /** A `target` or `formtarget` attribute in markup (they open other browsing contexts). */
  var TARGET_MARKUP = /(?:^|[\s"'/])(form)?target\s*=/i;
  var TARGET_ATTRIBUTES = ['target', 'formtarget'];
  var URL_ATTRIBUTES = ['src', 'href', 'xlink:href', 'srcset', 'poster', 'data', 'action', 'formaction', 'background', 'ping'];

  function text(input) {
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

  /**
   * Records and logs a hit; returns the TypeError to throw. `kind` is one of the pairs above (default NETWORK).
   */
  function refuse(api, input, kind) {
    var pair = kind || NETWORK;
    var url = input === undefined || input === null || input === '' ? '' : text(input);
    var hit = { api: api, url: url, kind: pair[0] };
    hits.push(hit);
    var message = pair[0] + ' blocked (' + api + (url ? ' ' + url : '') + '): ' + pair[1];
    try {
      log('[network-guard] ' + message);
    } catch (error) {
      // Logging is best effort.
    }
    listeners.slice().forEach(function (listener) {
      notify(listener, hit);
    });

    return new TypeError(message);
  }

  /** Defines `name` on `target` as a constant (falls back to a plain assignment). */
  function lock(target, name, value) {
    if (!target) {
      return;
    }
    try {
      Object.defineProperty(target, name, { value: value, writable: false, configurable: false, enumerable: false });
    } catch (error) {
      try {
        target[name] = value;
      } catch (ignored) {
        // keep the CSP and the network isolation as the remaining layers
      }
    }
  }

  // L1: the first listener of CSP violations, on window, in the capture phase (a page listener cannot pre-empt it).
  if (typeof root.addEventListener === 'function') {
    root.addEventListener('securitypolicyviolation', function (event) {
      refuse('CSP ' + (event.effectiveDirective || event.violatedDirective || 'policy'), event.blockedURI || '(inline)');
    }, true);
  }

  function pageUrl() {
    return String((root.location && root.location.href) || '');
  }

  function hasBase() {
    try {
      return Boolean(document && typeof document.querySelector === 'function' && document.querySelector('base'));
    } catch (error) {
      return false;
    }
  }

  /**
   * True for a URL of the page's own origin (same protocol and host; `ws:`/`wss:` count as `http:`/`https:` for a
   * socket), `data:` and `blob:`; false when it cannot be parsed, and always false once a <base> element exists.
   */
  function isLocal(input, socket) {
    try {
      if (hasBase()) {
        refuse('<base>', '', EMBED);
        return false;
      }
      var page = new root.URL(pageUrl());
      var base = (document && typeof document.baseURI === 'string' && document.baseURI) || page.href;
      var url = new root.URL(text(input), base);
      if (url.protocol === 'data:' || url.protocol === 'blob:') {
        return !socket;
      }
      var protocol = url.protocol;
      if (socket) {
        protocol = protocol === 'ws:' ? 'http:' : protocol === 'wss:' ? 'https:' : 'invalid:';
      }

      return protocol === page.protocol && url.host === page.host;
    } catch (error) {
      return false;
    }
  }

  guard = Object.freeze({
    /** A copy of the hits (the page cannot clear the real list). */
    get hits() {
      return hits.slice();
    },
    isLocal: isLocal,
    listen: function (listener) {
      listeners.push(listener);
      hits.slice().forEach(function (hit) {
        notify(listener, hit);
      });
    },
  });
  lock(root, '__networkGuard', guard);

  // Network APIs.
  ['fetch', 'fetchLater'].forEach(function (name) {
    if (typeof root[name] !== 'function') {
      return;
    }
    var original = root[name];
    root[name] = function (input, init) {
      if (!isLocal(input)) {
        if (name === 'fetch') {
          return Promise.reject(refuse(name, input));
        }
        throw refuse(name, input);
      }

      return original.call(root, input, init);
    };
  });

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

  /**
   * Replaces a constructor with one that refuses foreign URLs, keeping its prototype and static constants; the
   * prototype's `constructor` points to the guarded one too, so `new WebSocket.prototype.constructor(url)` is checked.
   */
  function wrapConstructor(name, socket) {
    var Original = root[name];
    if (typeof Original !== 'function') {
      return;
    }
    var Guarded = function (url) {
      if (!isLocal(url, socket)) {
        throw refuse(name, url);
      }

      return Reflect.construct(Original, Array.prototype.slice.call(arguments));
    };
    Guarded.prototype = Original.prototype;
    Object.getOwnPropertyNames(Original).forEach(function (key) {
      if (/^[A-Z_]+$/.test(key)) {
        try {
          Guarded[key] = Original[key];
        } catch (error) {
          // read-only statics stay out
        }
      }
    });
    if (Original.prototype) {
      lock(Original.prototype, 'constructor', Guarded);
    }
    lock(root, name, Guarded);
  }
  wrapConstructor('WebSocket', true);
  wrapConstructor('EventSource', false);
  wrapConstructor('WebTransport', false);

  var navigator = root.navigator;
  var NavigatorType = root.Navigator;
  var beaconOwner = NavigatorType && NavigatorType.prototype && typeof NavigatorType.prototype.sendBeacon === 'function'
    ? NavigatorType.prototype
    : navigator;
  if (beaconOwner && typeof beaconOwner.sendBeacon === 'function') {
    var originalBeacon = beaconOwner.sendBeacon;
    var guardedBeacon = function (url, data) {
      if (!isLocal(url)) {
        refuse('navigator.sendBeacon', url);

        return false;
      }

      return originalBeacon.call(this, url, data);
    };
    lock(beaconOwner, 'sendBeacon', guardedBeacon);
    if (navigator && beaconOwner !== navigator) {
      lock(navigator, 'sendBeacon', guardedBeacon);
    }
  }

  // Navigation (H2): cancel and report every navigation the page starts.
  var navigation = root.navigation;
  if (navigation && typeof navigation.addEventListener === 'function') {
    navigation.addEventListener('navigate', function (event) {
      refuse('navigation', event && event.destination ? event.destination.url : '', NAVIGATION);
      if (event && event.cancelable && typeof event.preventDefault === 'function') {
        event.preventDefault();
      }
    });
  }

  /** A function that reports and throws. */
  function refusing(api, kind, urlOf) {
    return function () {
      throw refuse(api, urlOf ? urlOf.apply(this, arguments) : '', kind);
    };
  }
  lock(root, 'open', refusing('window.open', NAVIGATION, function (url) {
    return url;
  }));
  [['HTMLFormElement', 'submit'], ['HTMLFormElement', 'requestSubmit'], ['HTMLAnchorElement', 'click'], ['HTMLAreaElement', 'click']].forEach(function (pair) {
    var type = root[pair[0]];
    if (type && type.prototype) {
      lock(type.prototype, pair[1], refusing(pair[0].replace(/^HTML|Element$/g, '').toLowerCase() + '.' + pair[1], NAVIGATION, function () {
        return this && (this.action || this.href) ? String(this.action || this.href) : '';
      }));
    }
  });
  ['RTCPeerConnection', 'webkitRTCPeerConnection', 'Worker', 'SharedWorker', 'XSLTProcessor'].forEach(function (name) {
    lock(root, name, refusing(name, API, function (first) {
      return first && typeof first === 'object' ? '' : first;
    }));
  });
  if (root.ServiceWorkerContainer && root.ServiceWorkerContainer.prototype) {
    lock(root.ServiceWorkerContainer.prototype, 'register', function (url) {
      return Promise.reject(refuse('navigator.serviceWorker.register', url, API));
    });
  }

  // Other browsing contexts (T24e M-D): document.open (with 3 arguments it is window.open), any element click, a
  // dispatched click event (it runs the activation behaviour of links, buttons and inputs), target attributes.
  var DocumentPrototype = root.Document && root.Document.prototype;
  lock(DocumentPrototype, 'open', refusing('document.open', NAVIGATION, function (first) {
    return arguments.length >= 3 ? first : '';
  }));
  var HTMLElementType = root.HTMLElement;
  lock(HTMLElementType && HTMLElementType.prototype, 'click', refusing('element.click', NAVIGATION, function () {
    return this && this.href ? String(this.href) : '';
  }));
  var EventTargetType = root.EventTarget;
  // T24g M1: the type is read through the getter of Event.prototype captured at load, so a page that gives the event
  // its own `type` property (or `Object.defineProperty(event, 'type', …)`) cannot present a click as something else.
  var eventTypeDescriptor = root.Event && root.Event.prototype ? Object.getOwnPropertyDescriptor(root.Event.prototype, 'type') : null;
  var eventTypeGetter = eventTypeDescriptor && typeof eventTypeDescriptor.get === 'function' ? eventTypeDescriptor.get : null;
  if (EventTargetType && EventTargetType.prototype && typeof EventTargetType.prototype.dispatchEvent === 'function') {
    var originalDispatch = EventTargetType.prototype.dispatchEvent;
    lock(EventTargetType.prototype, 'dispatchEvent', function (event) {
      var type = null;
      try {
        type = eventTypeGetter ? eventTypeGetter.call(event) : (event && event.type);
      } catch (error) {
        type = null; // not an Event: the original throws its own TypeError
      }
      if (type === 'click' || type === 'auxclick') {
        throw refuse('dispatchEvent ' + type, this && this.href ? String(this.href) : '', NAVIGATION);
      }

      return originalDispatch.apply(this, arguments);
    });
  }

  function targetName(name) {
    var lower = String(name).toLowerCase();
    var local = lower.indexOf(':') === -1 ? lower : lower.slice(lower.indexOf(':') + 1);

    return TARGET_ATTRIBUTES.indexOf(local) !== -1 ? local : null;
  }

  /** Wraps method `name` of `proto` so a target attribute (its name at argument `index`, or an Attr) is refused. */
  function guardAttributeMethod(proto, name, index, api) {
    if (!proto || typeof proto[name] !== 'function') {
      return;
    }
    var original = proto[name];
    lock(proto, name, function () {
      var subject = arguments[index];
      var attributeName = subject && typeof subject === 'object' ? subject.name : subject;
      var refused = targetName(attributeName);
      if (refused) {
        throw refuse(api + ' ' + refused, '', NAVIGATION);
      }

      return original.apply(this, arguments);
    });
  }
  var ElementPrototype = root.Element && root.Element.prototype;
  guardAttributeMethod(ElementPrototype, 'setAttribute', 0, 'setAttribute');
  guardAttributeMethod(ElementPrototype, 'setAttributeNS', 1, 'setAttributeNS');
  guardAttributeMethod(ElementPrototype, 'toggleAttribute', 0, 'toggleAttribute');
  guardAttributeMethod(ElementPrototype, 'setAttributeNode', 0, 'setAttributeNode');
  guardAttributeMethod(ElementPrototype, 'setAttributeNodeNS', 0, 'setAttributeNodeNS');
  var NamedNodeMapPrototype = root.NamedNodeMap && root.NamedNodeMap.prototype;
  guardAttributeMethod(NamedNodeMapPrototype, 'setNamedItem', 0, 'setNamedItem');
  guardAttributeMethod(NamedNodeMapPrototype, 'setNamedItemNS', 0, 'setNamedItemNS');
  [['HTMLAnchorElement', 'target'], ['HTMLAreaElement', 'target'], ['HTMLFormElement', 'target'], ['HTMLBaseElement', 'target'],
    ['HTMLButtonElement', 'formTarget'], ['HTMLInputElement', 'formTarget']].forEach(function (pair) {
    var type = root[pair[0]];
    var proto = type && type.prototype;
    var descriptor = proto ? Object.getOwnPropertyDescriptor(proto, pair[1]) : null;
    if (!descriptor || typeof descriptor.set !== 'function') {
      return;
    }
    try {
      Object.defineProperty(proto, pair[1], {
        get: descriptor.get,
        set: function () {
          throw refuse(pair[0].replace(/^HTML|Element$/g, '').toLowerCase() + '.' + pair[1], '', NAVIGATION);
        },
        configurable: false,
        enumerable: descriptor.enumerable,
      });
    } catch (error) {
      // the attribute methods and the MutationObserver below remain
    }
  });

  // Storage (T24c M1, T24e M-C): report and give nothing, wherever this Chrome defines the property (the window
  // itself for indexedDB, caches, localStorage and sessionStorage — [Global] interface members —; Navigator.prototype
  // for storage), so a getter taken from a prototype (`Object.getOwnPropertyDescriptor(Navigator.prototype,
  // 'storage').get`) is the refusing one too.
  function storageGetter(api) {
    return function () {
      refuse(api, '', STORAGE);

      return undefined;
    };
  }

  /** `target` and every object of its prototype chain that defines `name` as its own property. */
  function owners(target, name) {
    var list = [target];
    for (var object = Object.getPrototypeOf(target); object; object = Object.getPrototypeOf(object)) {
      if (Object.prototype.hasOwnProperty.call(object, name)) {
        list.push(object);
      }
    }

    return list;
  }

  function refuseStorage(target, name, api) {
    if (!target) {
      return;
    }
    var getter = storageGetter(api);
    owners(target, name).forEach(function (object) {
      try {
        Object.defineProperty(object, name, { get: getter, configurable: false, enumerable: false });
      } catch (error) {
        // already locked by the browser: the network isolation and the CSP remain
      }
    });
  }
  ['indexedDB', 'caches', 'localStorage', 'sessionStorage'].forEach(function (name) {
    refuseStorage(root, name, name);
  });
  refuseStorage(navigator, 'storage', 'navigator.storage');
  // T24g L1: storage buckets (each bucket has its own IndexedDB, caches and OPFS).
  refuseStorage(navigator, 'storageBuckets', 'navigator.storageBuckets');
  var StorageBucketType = root.StorageBucket;
  refuseStorage(StorageBucketType && StorageBucketType.prototype, 'indexedDB', 'StorageBucket.indexedDB');
  refuseStorage(StorageBucketType && StorageBucketType.prototype, 'caches', 'StorageBucket.caches');

  /** Methods of a storage interface prototype that report and reject (instances are out of reach; defence in depth). */
  function refuseStorageMethods(typeName, names) {
    var type = root[typeName];
    if (!type || !type.prototype) {
      return;
    }
    names.forEach(function (name) {
      if (typeof type.prototype[name] === 'function') {
        lock(type.prototype, name, function () {
          return Promise.reject(refuse(typeName + '.' + name, '', STORAGE));
        });
      }
    });
  }
  refuseStorageMethods('StorageManager', ['getDirectory', 'estimate', 'persist', 'persisted']);
  refuseStorageMethods('IDBFactory', ['open', 'deleteDatabase', 'databases']);
  refuseStorageMethods('CacheStorage', ['open', 'has', 'delete', 'keys', 'match']);
  refuseStorageMethods('StorageBucketManager', ['open', 'keys', 'delete']);
  refuseStorageMethods('StorageBucket', ['persist', 'persisted', 'estimate', 'setExpires', 'expires', 'getDirectory']);

  // Elements that embed, preconnect, refresh or change the base URL.
  function refusedName(name) {
    var lower = String(name).toLowerCase();
    var local = lower.indexOf(':') === -1 ? lower : lower.slice(lower.indexOf(':') + 1);

    return REFUSED.indexOf(local) !== -1 ? local : null;
  }

  function checkMarkup(api, markup) {
    var text = String(markup);
    var match = REFUSED_MARKUP.exec(text);
    if (match) {
      throw refuse(api, '<' + match[1].toLowerCase() + '>', EMBED);
    }
    var target = TARGET_MARKUP.exec(text);
    if (target) {
      throw refuse(api, (target[1] ? 'formtarget' : 'target') + '=', NAVIGATION);
    }
  }

  var DocumentType = root.Document;
  if (DocumentType && DocumentType.prototype) {
    ['createElement', 'createElementNS'].forEach(function (name) {
      var original = DocumentType.prototype[name];
      if (typeof original !== 'function') {
        return;
      }
      lock(DocumentType.prototype, name, function () {
        var tag = refusedName(name === 'createElement' ? arguments[0] : arguments[1]);
        if (tag) {
          throw refuse('document.' + name, '<' + tag + '>', EMBED);
        }

        return original.apply(this, arguments);
      });
    });
    ['write', 'writeln'].forEach(function (name) {
      lock(DocumentType.prototype, name, refusing('document.' + name, EMBED));
    });
    if (typeof DocumentType.parseHTMLUnsafe === 'function') {
      var originalParse = DocumentType.parseHTMLUnsafe;
      lock(DocumentType, 'parseHTMLUnsafe', function (markup) {
        checkMarkup('Document.parseHTMLUnsafe', markup);

        return originalParse.apply(this, arguments);
      });
    }
  }

  /** Wraps the setter of `name` on `proto` so markup with a refused element is refused. */
  function guardSetter(proto, name, api) {
    if (!proto) {
      return;
    }
    var descriptor = Object.getOwnPropertyDescriptor(proto, name);
    if (!descriptor || typeof descriptor.set !== 'function') {
      return;
    }
    try {
      Object.defineProperty(proto, name, {
        get: descriptor.get,
        set: function (value) {
          checkMarkup(api, value);
          descriptor.set.call(this, value);
        },
        configurable: false,
        enumerable: descriptor.enumerable,
      });
    } catch (error) {
      // keep the MutationObserver below as the remaining layer
    }
  }

  /** Wraps method `name` of `proto`; `index` is the argument holding markup. */
  function guardMethod(proto, name, index, api) {
    if (!proto || typeof proto[name] !== 'function') {
      return;
    }
    var original = proto[name];
    lock(proto, name, function () {
      checkMarkup(api, arguments[index]);

      return original.apply(this, arguments);
    });
  }

  var ElementType = root.Element;
  var ShadowRootType = root.ShadowRoot;
  guardSetter(ElementType && ElementType.prototype, 'innerHTML', 'innerHTML');
  guardSetter(ElementType && ElementType.prototype, 'outerHTML', 'outerHTML');
  guardSetter(ShadowRootType && ShadowRootType.prototype, 'innerHTML', 'innerHTML');
  guardMethod(ElementType && ElementType.prototype, 'insertAdjacentHTML', 1, 'insertAdjacentHTML');
  guardMethod(ElementType && ElementType.prototype, 'setHTMLUnsafe', 0, 'setHTMLUnsafe');
  guardMethod(ShadowRootType && ShadowRootType.prototype, 'setHTMLUnsafe', 0, 'setHTMLUnsafe');
  guardMethod(root.Range && root.Range.prototype, 'createContextualFragment', 0, 'createContextualFragment');
  guardMethod(root.DOMParser && root.DOMParser.prototype, 'parseFromString', 0, 'DOMParser.parseFromString');

  // T24g M2: documents made from scratch can have a refused element as their root (`createDocument(ns, 'iframe')`),
  // ready to be adopted into the page; an `execCommand` insert parses markup. DOMImplementation.createHTMLDocument has
  // no element-name argument (its elements are html, head, body, title; every other one comes from the guarded
  // Document.createElement, innerHTML, …), so only createDocument needs the name check.
  var DOMImplementationPrototype = root.DOMImplementation && root.DOMImplementation.prototype;
  if (DOMImplementationPrototype && typeof DOMImplementationPrototype.createDocument === 'function') {
    var originalCreateDocument = DOMImplementationPrototype.createDocument;
    lock(DOMImplementationPrototype, 'createDocument', function (namespace, qualifiedName) {
      var tag = refusedName(qualifiedName === null || qualifiedName === undefined ? '' : qualifiedName);
      if (tag) {
        throw refuse('DOMImplementation.createDocument', '<' + tag + '>', EMBED);
      }

      return originalCreateDocument.apply(this, arguments);
    });
  }
  if (DocumentType && DocumentType.prototype && typeof DocumentType.prototype.execCommand === 'function') {
    var originalExecCommand = DocumentType.prototype.execCommand;
    lock(DocumentType.prototype, 'execCommand', function (commandId, showUi, value) {
      var command = String(commandId).toLowerCase();
      if (command === 'inserthtml' || command === 'inserttext') {
        checkMarkup('execCommand ' + command, value);
      }

      return originalExecCommand.apply(this, arguments);
    });
  }

  // A page that somehow holds an embedding element still gets no window or document out of it.
  ['HTMLIFrameElement', 'HTMLFrameElement', 'HTMLObjectElement'].forEach(function (typeName) {
    var proto = root[typeName] && root[typeName].prototype;
    ['contentWindow', 'contentDocument'].forEach(function (name) {
      var descriptor = proto ? Object.getOwnPropertyDescriptor(proto, name) : null;
      if (!descriptor) {
        return;
      }
      try {
        Object.defineProperty(proto, name, {
          get: function () {
            throw refuse(typeName + '.' + name, '', EMBED);
          },
          configurable: false,
          enumerable: descriptor.enumerable,
        });
      } catch (error) {
        // already locked by the browser: the element rules and the network isolation remain
      }
    });
  });

  /** URLs of a `srcset` value (`a.png 1x, b.png 2x`). */
  function srcsetUrls(value) {
    return String(value).split(',').map(function (part) {
      return part.trim().split(/\s+/)[0];
    }).filter(function (part) {
      return part !== '';
    });
  }

  /**
   * Removes a refused element (base, iframe, …, meta with http-equiv) and every URL attribute of `element` that
   * points to another origin, recording a hit for each.
   */
  function checkElement(element) {
    if (!element || typeof element.getAttribute !== 'function') {
      return;
    }
    var tag = refusedName(element.localName || element.tagName || '');
    if (tag && (tag !== 'meta' || element.hasAttribute('http-equiv'))) {
      if (element.parentNode) {
        element.parentNode.removeChild(element);
      }
      refuse('<' + tag + '>', '', EMBED);

      return;
    }
    TARGET_ATTRIBUTES.forEach(function (name) {
      if (element.hasAttribute(name)) {
        element.removeAttribute(name);
        refuse('<' + String(element.tagName || '').toLowerCase() + ' ' + name + '>', '', NAVIGATION);
      }
    });
    URL_ATTRIBUTES.forEach(function (name) {
      var value = element.getAttribute(name);
      if (value === null || value === '') {
        return;
      }
      var urls = name === 'srcset' ? srcsetUrls(value) : [value];
      var foreign = urls.filter(function (url) {
        return !/^\s*#/.test(url) && !/^\s*javascript:/i.test(url) && !isLocal(url);
      });
      if (foreign.length > 0) {
        element.removeAttribute(name);
        refuse('<' + String(element.tagName || '').toLowerCase() + ' ' + name + '>', foreign[0]);
      }
    });
  }

  function checkTree(node) {
    checkElement(node);
    if (node && typeof node.querySelectorAll === 'function') {
      Array.prototype.forEach.call(node.querySelectorAll('*'), checkElement);
    }
  }

  if (document && typeof root.MutationObserver === 'function') {
    var observer = new root.MutationObserver(function (records) {
      records.forEach(function (record) {
        if (record.type === 'attributes') {
          checkElement(record.target);
        }
        Array.prototype.forEach.call(record.addedNodes || [], function (node) {
          if (node && node.nodeType === 1) {
            checkTree(node);
          }
        });
      });
    });
    observer.observe(document.documentElement || document, { childList: true, subtree: true, attributes: true, attributeFilter: URL_ATTRIBUTES.concat(['http-equiv'], TARGET_ATTRIBUTES) });
  }

  /**
   * Elements HyperFrames injects ahead of the page's own head in every render and snapshot. Asked only for the
   * elements before the CSP meta (see shapeProblem): the static prefix rule leaves the page nothing it could author
   * there (only whitespace between `<head>` and the CSP meta; no markup inside `<html>` attributes, T24e H-A), so
   * whatever this accepts came from HyperFrames.
   */
  function injectedByHyperFrames(element) {
    var tag = element.tagName;
    if (tag === 'META') {
      return element.attributes.length === 1 && element.getAttribute('name') === 'hyperframes-preview-for-another-site';
    }
    if ((tag !== 'SCRIPT' && tag !== 'STYLE') || element.hasAttribute('src')) {
      return false;
    }
    for (var i = 0; i < element.attributes.length; i += 1) {
      if (/^data-(hf|hyperframes)(-|$)/.test(element.attributes[i].name)) {
        return true;
      }
    }

    return tag === 'SCRIPT' && /__HF_|__hf|hyperframes/i.test(element.textContent || '');
  }

  function isPolicyMeta(element) {
    return Boolean(element) && element.tagName === 'META' && element.attributes.length === 2
      && String(element.getAttribute('http-equiv')).toLowerCase() === 'content-security-policy'
      && element.getAttribute('content') === POLICY;
  }

  /** Null when the page is shaped as expected, else what is wrong. */
  function shapeProblem() {
    var head = document ? document.head : null;
    if (!self || !head || self.parentNode !== head) {
      return 'guard.js is not a script of <head>';
    }
    var meta = self.previousElementSibling;
    if (!isPolicyMeta(meta)) {
      return 'the element right before guard.js is not the Content-Security-Policy meta with the expected policy';
    }
    for (var element = meta.previousElementSibling; element; element = element.previousElementSibling) {
      if (!injectedByHyperFrames(element)) {
        return 'an element of the page comes before the Content-Security-Policy meta: <' + String(element.tagName).toLowerCase() + '>';
      }
    }

    return null;
  }

  if (document) {
    var problem = shapeProblem();
    if (problem) {
      var shape = 'page shape refused: ' + problem + '; ' + SHAPE[1];
      hits.push({ api: 'shape', url: '', kind: SHAPE[0] });
      try {
        log('[network-guard] ' + shape);
      } catch (error) {
        // best effort; the exception below fails the page anyway
      }
      throw new TypeError(shape);
    }
  }
})(typeof window !== 'undefined' ? window : globalThis);
