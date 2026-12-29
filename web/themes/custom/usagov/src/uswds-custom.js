/**
 * @file
 * USWDS JavaScript, limited to the components USA.gov actually renders.
 *
 * Built by `npm run build:uswds-js` into scripts/uswds-custom.min.js, which
 * the global-styling library loads instead of the full scripts/uswds.min.js
 * (USAGOV-1254). The full bundle shipped ~60 KB of unused component code on
 * every page.
 *
 * This mirrors node_modules/@uswds/uswds/packages/uswds-core/src/js/start.js
 * with a shorter component list. If a template or content starts using
 * another USWDS JS component (character count, date picker, file input,
 * tooltip, sortable table, validation, ...), add it below.
 */

/* eslint-disable strict */
const domready = require("domready");

// GLOBAL variable to indicate that uswds.js has loaded (read by uswds-init.js).
window.uswdsPresent = true;

require("../node_modules/@uswds/uswds/packages/uswds-core/src/js/polyfills");
const uswds = require("../node_modules/@uswds/uswds/packages/uswds-core/src/js/config");
const svg4everybody = require("../node_modules/@uswds/uswds/packages/uswds-core/src/js/polyfills/svg4everybody");

// Same keys, same order as uswds-core/src/js/index.js.
const components = {
  "accordion": require("@uswds/uswds/js/usa-accordion"),
  "banner": require("@uswds/uswds/js/usa-banner"),
  "comboBox": require("@uswds/uswds/js/usa-combo-box"),
  "inputPrefixSuffix": require("@uswds/uswds/js/usa-input-prefix-suffix"),
  "modal": require("@uswds/uswds/js/usa-modal"),
  // USWDS 3.0.1 keeps the header navigation behavior in usa-sidenav.
  "navigation": require("@uswds/uswds/js/usa-sidenav"),
  "search": require("@uswds/uswds/js/usa-search"),
  "skipnav": require("@uswds/uswds/js/usa-skipnav"),
};

uswds.components = components;

domready(() => {
  const target = document.body;
  Object.keys(components).forEach((key) => {
    const behavior = components[key];
    behavior.on(target);
  });
  svg4everybody();
});
