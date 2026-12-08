// whatsapp-service adalah aplikasi Node.js CommonJS terpisah dari frontend
// POS. Tanpa konfigurasi ini, ESLint memakai .eslintrc.cjs di root repo
// (env browser) untuk file di folder ini, sehingga require/process/Buffer
// dilaporkan "is not defined" padahal valid di Node.
module.exports = {
    root: true,
    env: { node: true, es2022: true },
    parserOptions: { ecmaVersion: 'latest', sourceType: 'script' },
    extends: ['eslint:recommended'],
    rules: {
        'no-empty': 'warn',
    },
};
