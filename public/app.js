// Crew Call shared helpers. Pages load theme.css and theme.js from the layout's overlay for the look.
(function () {
  "use strict";
  var base = (function () {
    var s = document.currentScript && document.currentScript.getAttribute("src");
    return s ? s.replace(/app\.js(\?.*)?$/, "") : "";
  })();

  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }

  var csrf = "";
  async function api(action, data, opts) {
    var init = { method: data ? "POST" : "GET", credentials: "same-origin", cache: "no-store", headers: {} };
    var url = base + "api.php?a=" + encodeURIComponent(action);
    if (data && opts && opts.get) {
      init.method = "GET";
      url += "&" + new URLSearchParams(data).toString();
    } else if (data) {
      init.headers["Content-Type"] = "application/json";
      init.body = JSON.stringify(data);
    }
    if (csrf) init.headers["X-CSRF"] = csrf;
    var res = await fetch(url, init);
    var body = {};
    try { body = await res.json(); } catch (e) {}
    if (!res.ok) {
      var err = new Error(body.error || "the server answered " + res.status);
      err.status = res.status;
      throw err;
    }
    return body;
  }

  var config = null;
  async function loadConfig() {
    if (!config) config = await api("config");
    return config;
  }

  function jobLabel(id) {
    var j = (config && config.jobs || []).find(function (x) { return x.id === id; });
    return j ? j.label : id;
  }

  function time12(t) {
    if (!t) return "";
    var h = parseInt(t.slice(0, 2), 10), m = t.slice(3, 5);
    var ap = h < 12 ? "am" : "pm";
    h = h % 12 || 12;
    return h + ":" + m + " " + ap;
  }

  function dateLong(d) {
    if (!d) return "";
    var parts = d.split("-");
    var dt = new Date(+parts[0], +parts[1] - 1, +parts[2]);
    return dt.toLocaleDateString(undefined, { weekday: "long", year: "numeric", month: "long", day: "numeric" });
  }

  // Fill {name} placeholders from an object; unknown names stay as they are.
  function fill(template, values) {
    return String(template || "").replace(/\{([a-z_]+)\}/g, function (m, k) {
      return Object.prototype.hasOwnProperty.call(values, k) ? values[k] : m;
    });
  }

  function sessionValues(s, link) {
    return {
      title: s.title, number: s.number || "", date: s.date, date_long: dateLong(s.date),
      doors: time12(s.doors), briefing: time12(s.briefing), trains: time12(s.trains), end_time: time12(s.end_time),
      story: s.story || "", rsvp_link: link || "", name: config ? config.name : "",
    };
  }

  function show(id, on) {
    var el = document.getElementById(id);
    if (el) el.hidden = !on;
  }

  function say(el, msg, kind) {
    if (typeof el === "string") el = document.getElementById(el);
    if (!el) return;
    el.textContent = msg || "";
    el.className = "cc-msg" + (kind ? " cc-msg-" + kind : "");
    el.hidden = !msg;
  }

  window.CrewCall = {
    base: base, esc: esc, api: api, loadConfig: loadConfig, jobLabel: jobLabel, time12: time12,
    dateLong: dateLong, fill: fill, sessionValues: sessionValues, show: show, say: say,
    setCsrf: function (t) { csrf = t || ""; },
  };
})();
