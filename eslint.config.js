/** @type {import('eslint').Linter.Config} */
module.exports = [
  {
    languageOptions: {
      ecmaVersion: "2022",
      sourceType: "module",
      globals: {
        // Browser globals - DOM API
        window: true,
        document: true,
        navigator: true,
        location: true,
        history: true,
        setTimeout: true,
        clearTimeout: true,
        setInterval: true,
        clearInterval: true,
        fetch: true,

        // Node.js globals
        process: true,
        console: true,
        module: true,
        exports: true,
        require: true,
        __dirname: true,
        __filename: true,
      },
    },
    rules: {
      // Keep no-undef as error but now these won't trigger
      "no-undef": "error",

      // Best practice rules
      "eqeqeq": "error",
      "strict": "error",
    },
  },
];