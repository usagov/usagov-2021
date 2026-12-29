/**
 * @file
 * Dependency-free copy of uswds_ckeditor_integration's frontend accordion fix.
 *
 * Replaces modules/contrib/uswds_ckeditor_integration/js/aftermarket/uswds_accordion.js
 * (see usagov_library_info_alter()) so pages don't need jQuery just for this.
 * Keep the behavior identical to the contrib version.
 */
(function (Drupal) {
  "use strict";

  Drupal.behaviors.uswds_ckeditor_integration_accordion = {
    attach(context, settings) {
      // Seems to be a bug in ckeditor5 using buttons and maintaining text
      // See https://github.com/ckeditor/ckeditor5/issues/13268
      document.querySelectorAll('.text-formatted div.usa-accordion__button').forEach(function (element) {
        const outer = element.outerHTML;

        // Replace opening tag
        let regex = new RegExp(`<${element.tagName}`, 'i');
        let newTag = outer.replace(regex, '<button');

        // Replace closing tag
        regex = new RegExp(`</${element.tagName}`, 'i');
        newTag = newTag.replace(regex, '</button');

        element.outerHTML = newTag;
      });

      let containerCounter = 0;
      document.querySelectorAll('main .text-formatted .usa-accordion').forEach(function (accordion) {
        let itemCounter = 0;
        accordion.querySelectorAll('.usa-accordion__button').forEach(function (button) {
          if (!button.getAttribute('aria-controls')) {
            button.setAttribute('aria-controls', `${containerCounter}-${itemCounter}`);
            itemCounter++;
          }
        });

        itemCounter = 0;
        accordion.querySelectorAll('.usa-accordion__content').forEach(function (content) {
          if (!content.getAttribute('id')) {
            content.setAttribute('id', `${containerCounter}-${itemCounter}`);
            itemCounter++;
          }
        });

        containerCounter++;
      });
    },
  };
})(Drupal);
