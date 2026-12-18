(function () {
  "use strict";

  function getCallCenterWaitTime() {
    let jsonSeconds;
    let jsonTimestamp;
    fetch("https://s3-us-gov-west-1.amazonaws.com/cg-4d6fb302-315f-403e-a96e-a7563ccddd3d/1.0/waittime.json")
      .then(function (response) {
        if (!response.ok) {
          throw new Error(response.status + " " + response.statusText);
        }
        return response.json();
      })
      .then(function (response) {
        if (window.location.pathname === "/phone") {
          jsonSeconds = response.call.estimatedWaitTimeSeconds.en;
        }
        else if (window.location.pathname === "/es/llamenos") {
          jsonSeconds = response.call.estimatedWaitTimeSeconds.sp;
        }
        else if (window.location.pathname === "/chat") {
          jsonSeconds = response.chat.estimatedWaitTimeSeconds.en;
        }
        else if (window.location.pathname === "/es/chat") {
          jsonSeconds = response.chat.estimatedWaitTimeSeconds.sp;
        }

        jsonTimestamp = response.timestamp;
        createDisplayWaitTime(jsonSeconds, jsonTimestamp);
      })
      .catch(function (error) {
        console.log("error: ", error);
      });
  }

  function checkTimeStamp(timestamp) {
    let timeOfEstimate = timestamp ? timestamp : 0;
    if (Date.now() / 1000 - timeOfEstimate < 600) {
      return true;
    }
  }

  function createDisplayWaitTime(actualSeconds, timestamp) {
    // If the estimated time was captured over 10 minutes ago, remain silent.
    if (checkTimeStamp(timestamp)) {
      let displayTime;
      if (actualSeconds !== -1 && shouldDisplay()) {
        if (actualSeconds < 60) {
          displayTime = 1;
        }
        else {
          displayTime = Math.round(actualSeconds / 60);
        }
        displayWaitTime(displayTime);
      }
      else {
        injectCSS();
      }
    }
  }


  /**
   * Inject CSS to hide Call Center related elements on the page.
   */
  function injectCSS() {
    const visibleElements = document.querySelectorAll('[data-contact-callout="visible"]');
    visibleElements.forEach(element => {
      element.setAttribute('data-contact-callout', 'hidden');
      element.style.display = 'none';
    });
  }
  function displayWaitTime(displayTime) {
    let docLang = [document.documentElement.lang];

    let plural = displayTime > 1;
    const plurals = plural ? "s" : "";

    const displayText =
      docLang[0] === "es"
        ? `El tiempo aproximado de espera es <strong>${displayTime} minuto${plurals}</strong>.`
        : `The current estimated wait time is <strong>${displayTime} minute${plurals}</strong>.`;

    document.querySelectorAll('div[data-call-wait="showTime"]').forEach(function (element) {
      element.outerHTML = `<div class="paragraph paragraph--type--uswds-alert paragraph--view-mode--embed paragraph--id--2485 usa-alert usa-alert--slim usa-alert--no-icon" data-call-wait='showTime'><div class="usa-alert__body"> <div class="field field--name-field-alert-body field--type-text field--label-hidden field__item">${displayText}</div> </div> </div>`;
    });
  }
  function shouldDisplay() {
    // Generate a random number between 0 and 1
    const randomNumber = Math.random();
    // Return true if the number is less than 0.8 (80%)
    return randomNumber < 0.8;
  }

  // apply to all pages
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", getCallCenterWaitTime);
  }
  else {
    getCallCenterWaitTime();
  }
})();
