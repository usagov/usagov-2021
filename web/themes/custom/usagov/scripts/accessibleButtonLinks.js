(function () {
  "use strict";

  function init() {
    document.querySelectorAll('a.usa-button[role="button"]').forEach(function (link) {
      link.addEventListener('keydown', function (ev) {
        if (ev.code === "Space") {
          this.click();
          ev.preventDefault();
        }
      });
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  }
  else {
    init();
  }
})();
