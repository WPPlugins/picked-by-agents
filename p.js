// Picked by Agents page script. The connector on a site adds it to the site's
// pages. It reports page views and the steps people take toward becoming a
// customer: tapping a phone number, sending a form, going to a booking site.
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
      var a = e.target && e.target.closest && e.target.closest("a[href]");
      if (!a) return;
      var scheme = (a.getAttribute("href").match(/^(tel|mailto|sms):/i) ||
        [])[1];
      if (scheme)
        send(
          { tel: "call", mailto: "email", sms: "text" }[scheme.toLowerCase()],
        );
      else if (/^https?:$/.test(a.protocol) && a.hostname !== location.hostname)
        send("out", a.hostname + a.pathname);
    },
    true,
  );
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
