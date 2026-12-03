(function () {
  "use strict";

  function initColorSync() {
    document.querySelectorAll("[data-mpwpb-color-pair]").forEach(function (wrap) {
      var picker = wrap.querySelector('input[type="color"]');
      var text = wrap.querySelector('input[type="text"]');
      if (!picker || !text) return;
      picker.addEventListener("input", function () {
        text.value = picker.value;
      });
      text.addEventListener("input", function () {
        if (/^#[0-9a-f]{6}$/i.test(text.value.trim())) {
          picker.value = text.value.trim();
        }
      });
    });
  }

  function initCopyButtons() {
    document.querySelectorAll("[data-mpwpb-copy]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var targetId = btn.getAttribute("data-mpwpb-copy");
        var statusId = btn.getAttribute("data-mpwpb-copy-status");
        var el = targetId ? document.getElementById(targetId) : null;
        var val = el ? (el.value !== undefined ? el.value : el.textContent) : "";
        if (!val) return;

        var done = function () {
          if (statusId) {
            var st = document.getElementById(statusId);
            if (st) {
              st.textContent = "Copied!";
              setTimeout(function () {
                st.textContent = "";
              }, 2400);
            }
          }
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(val).then(done).catch(done);
        } else if (el && el.select) {
          el.select();
          try {
            document.execCommand("copy");
          } catch (e) {}
          done();
        }
      });
    });
  }

  function initMediaPickers() {
    if (!window.wp || !window.wp.media) return;
    document.querySelectorAll("[data-mpwpb-media-btn]").forEach(function (btn) {
      btn.addEventListener("click", function (e) {
        e.preventDefault();
        var inputId = btn.getAttribute("data-mpwpb-media-input");
        var previewId = btn.getAttribute("data-mpwpb-media-preview");
        var input = inputId ? document.getElementById(inputId) : null;
        var preview = previewId ? document.getElementById(previewId) : null;
        if (!input) return;

        var frame = window.wp.media({
          title: btn.getAttribute("data-mpwpb-media-title") || "Select App Image",
          button: { text: "Use Image" },
          multiple: false,
          library: { type: "image" },
        });
        frame.on("select", function () {
          var attachment = frame.state().get("selection").first();
          var data = attachment ? attachment.toJSON() : null;
          if (!data || !data.url) return;
          input.value = data.url;
          if (preview) {
            preview.innerHTML = "";
            var img = document.createElement("img");
            img.src = data.url;
            img.alt = "";
            preview.appendChild(img);
          }
        });
        frame.open();
      });
    });
  }

  document.addEventListener("DOMContentLoaded", function () {
    initColorSync();
    initCopyButtons();
    initMediaPickers();
  });
})();
