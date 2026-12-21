'use strict';
const tls = require('node:tls');
const connect = tls.connect;

tls.connect = function (...args) {
  const options = args[0];
  if (options && typeof options === 'object' &&
      (options.servername || options.host) === 'registry.npmjs.org') {
    args[0] = {...options, ecdhCurve: 'X25519'};
  }
  return Reflect.apply(connect, this, args);
};
