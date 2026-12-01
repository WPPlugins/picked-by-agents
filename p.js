// Picked by Agents page script. The connector on a site adds it to the site's
// pages. It reports page views and the steps people take toward becoming a
// customer: tapping a phone number, copying it, sending a form, going to a
// booking site, pressing a button (by the label the site gave it).
// No cookies, nothing kept in the browser, and nothing typed into a form is
// ever read.
// ponytail: counts page loads; a site that changes pages without loading
// (a single-page app) shows as one view. Watch history changes if one signs up.
(function () {
  var me = document.currentScript;
  var id = me && me.getAttribute("data-pba");
  // Once a page, even where two connectors both add it; never for automation.
  if (!id || window.__pba || navigator.webdriver) return;
  window.__pba = 1;
  // A copy shipped inside a connector names where to report; else it reports
  // where it was loaded from.
  var to = new URL("/connect-api/e", me.getAttribute("data-home") || me.src)
    .href;
  function send(kind, target) {
    try {
      navigator.sendBeacon(
        to,
        JSON.stringify({
          id: id,
          kind: kind,
          path: location.pathname + location.search,
          referrer: document.referrer,
          target: target || null,
        }),
      );
    } catch {
      // The site never hears about our problems.
    }
  }
  // A page the browser loaded ahead of time counts when someone sees it.
  if (document.prerendering)
    document.addEventListener("prerenderingchange", function () {
      send("view");
    });
  else send("view");
  document.addEventListener(
    "click",
    function (e) {
      var t = e.target && e.target.closest ? e.target : null;
      if (!t) return;
      var a = t.closest("a[href]");
      var scheme =
        a && (a.getAttribute("href").match(/^(tel|mailto|sms):/i) || [])[1];
      if (scheme)
        return send(
          { tel: "call", mailto: "email", sms: "text" }[scheme.toLowerCase()],
        );
      if (a && /^https?:$/.test(a.protocol) && a.hostname !== location.hostname)
        send("out", a.hostname + a.pathname);
      // A button, or a link dressed as one. The label is the site's own
      // words; a form's send button is counted when the form is sent.
      var b = t.closest(
        "button,[role=button],input[type=button],a[class*=button],a[class*=btn]",
      );
      if (!b || (b.form && b.type === "submit")) return;
      var label = (b.innerText || b.value || b.getAttribute("aria-label") || "")
        .replace(/\s+/g, " ")
        .trim()
        .slice(0, 80);
      if (label) send("click", label);
    },
    true,
  );
  // Someone at a computer copies the number to dial it. Only that it looks
  // like a phone number is sent, never the text, and never from a field.
  document.addEventListener("copy", function () {
    var el = document.activeElement;
    if (el && /^(input|textarea)$/i.test(el.tagName)) return;
    var text = String(window.getSelection() || "").trim();
    if (
      /^\+?[\d\s().-]{7,20}$/.test(text) &&
      text.replace(/\D/g, "").length >= 7
    )
      send("copy");
  });
  document.addEventListener(
    "submit",
    function (e) {
      var f = e.target;
      // Not the site's search box.
      if (
        !f ||
        !f.getAttribute ||
        /^get$/i.test(f.getAttribute("method") || "") ||
        f.getAttribute("role") === "search"
      )
        return;
      send("form", (f.getAttribute("action") || f.id || "").slice(0, 200));
    },
    true,
  );
})();
