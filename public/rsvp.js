(async function () {
  "use strict";
  var C = window.CrewCall;
  var token = new URLSearchParams(location.search).get("t") || "";
  var form = document.getElementById("form");
  var keyName = "crewcall.rsvp." + token;
  var session, cfg;
  try {
    cfg = await C.loadConfig();
    document.querySelectorAll("[data-fill=name]").forEach(function (el) { el.textContent = cfg.name; });
    session = (await C.api("session", { t: token }, { get: true })).session;
  } catch (err) {
    C.say("msg", err.message + ". Ask the host for a new link.", "bad");
    return;
  }
  document.title = session.title + (session.number ? " #" + session.number : "");
  document.getElementById("title").textContent = document.title;
  document.getElementById("when").textContent = C.dateLong(session.date);
  var times = [["Doors", session.doors], ["Briefing", session.briefing], ["Trains", session.trains], ["Ends", session.end_time]];
  document.getElementById("times").innerHTML = times.filter(function (t) { return t[1]; }).map(function (t) {
    return "<span>" + C.esc(t[0]) + " <b>" + C.esc(C.time12(t[1])) + "</b></span>";
  }).join("");
  document.getElementById("ics").href = C.base + "api.php?a=ics&t=" + encodeURIComponent(token);
  var story = document.getElementById("story");
  story.textContent = session.story;
  story.closest("details").hidden = !session.story;
  C.show("s-session", true);

  if (session.status === "cancelled") return C.say("msg", "This session is cancelled.", "bad");
  if (session.status !== "open") return C.say("msg", "Answers for this session are closed. Contact the host if your plans changed.");

  document.getElementById("intro").textContent = cfg.texts.rsvp_intro || "";
  var byId = {};
  cfg.jobs.forEach(function (j) { byId[j.id] = j; });
  var box = document.getElementById("jobs");
  session.jobs.forEach(function (id) {
    var j = byId[id];
    if (!j) return;
    var l = document.createElement("label");
    l.className = "cc-inline";
    l.innerHTML = '<input type="checkbox" name="jobs" value="' + C.esc(j.id) + '" data-remote="' + (j.remote_ok ? 1 : 0) + '"> ' +
      C.esc(j.label) + (j.sheet ? ' <a href="' + C.esc(j.sheet) + '" target="_blank" rel="noopener">(sheet)</a>' : "") +
      (j.remote_ok ? ' <span class="cc-pill">remote OK</span>' : "");
    box.appendChild(l);
  });
  box.hidden = !box.querySelector("input");
  document.getElementById("where").hidden = !cfg.jobs.some(function (j) { return j.remote_ok && session.jobs.indexOf(j.id) >= 0; });

  box.addEventListener("change", function () {
    var picked = box.querySelectorAll("input:checked");
    box.querySelectorAll("input").forEach(function (i) { i.disabled = !i.checked && picked.length >= 2; });
  });

  var saved = {};
  try { saved = JSON.parse(localStorage.getItem(keyName) || "{}"); } catch (e) {}
  if (saved.name) form.elements.name.value = saved.name;
  if (saved.email) form.elements.email.value = saved.email;
  form.hidden = false;
  if (saved.key) C.say("msg", "You already answered from this browser. Change anything below and send it again.");

  // Confirmed crew see the first names of the others; the server checks the answer and the edit key.
  async function showCrew(email, key) {
    var sec = document.getElementById("crew"), ul = document.getElementById("crew-list");
    sec.hidden = true;
    ul.textContent = "";
    if (!email || !key) return;
    try {
      var out = await C.api("crew", { t: token, email: email, key: key });
      out.crew.forEach(function (p) {
        var li = document.createElement("li");
        li.textContent = p.first_name + (p.you ? " (you)" : "");
        ul.appendChild(li);
      });
      sec.hidden = !out.crew.length;
    } catch (e) { /* not a confirmed answer, or no key: show nothing */ }
  }
  if (saved.key) showCrew(saved.email, saved.key);

  form.addEventListener("submit", async function (ev) {
    ev.preventDefault();
    var fd = new FormData(form);
    if (!fd.get("answer")) return C.say("msg", "Pick yes, maybe or no.", "bad");
    var mode = fd.get("mode") || "in_person";
    var jobs = fd.getAll("jobs");
    if (mode === "remote" && jobs.some(function (id) { return !(byId[id] && byId[id].remote_ok); })) {
      return C.say("msg", "Some jobs you picked need you at the layout. Pick remote jobs only, or choose 'At the layout'.", "bad");
    }
    var btn = form.querySelector("button[type=submit]");
    btn.disabled = true;
    try {
      var out = await C.api("rsvp", {
        t: token, name: fd.get("name"), email: fd.get("email"), answer: fd.get("answer"), mode: mode,
        jobs: jobs, note: fd.get("note"), key: saved.key || "",
      });
      saved = { name: fd.get("name"), email: fd.get("email"), key: out.key };
      try { localStorage.setItem(keyName, JSON.stringify(saved)); } catch (e) {}
      var a = fd.get("answer");
      C.say("msg", a === "yes" ? "Thank you, see you there. The host will send the details and your job before the session."
        : a === "maybe" ? "Thank you. Let the host know when you are sure." : "Thank you for letting us know. Next time!", "ok");
      await showCrew(saved.email, saved.key);
    } catch (err) {
      C.say("msg", err.message, "bad");
    }
    btn.disabled = false;
  });
})();
