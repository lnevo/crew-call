(async function () {
  "use strict";
  var C = window.CrewCall;
  var form = document.getElementById("form");
  try {
    var cfg = await C.loadConfig();
    document.querySelectorAll("[data-fill=name]").forEach(function (el) { el.textContent = cfg.name; });
    var state = await C.api("signup_state");
    if (!state.open) {
      document.getElementById("intro").textContent = cfg.texts.signup_closed || "Sign-up is closed right now.";
      return;
    }
    document.getElementById("intro").textContent = cfg.texts.signup_intro || "";
    var box = document.getElementById("jobs");
    cfg.jobs.forEach(function (j) {
      var l = document.createElement("label");
      l.className = "cc-inline";
      l.innerHTML = '<input type="checkbox" name="interests" value="' + C.esc(j.id) + '"> ' + C.esc(j.label);
      box.appendChild(l);
    });
    form.hidden = false;
  } catch (err) {
    C.say("msg", err.message, "bad");
    return;
  }
  form.addEventListener("submit", async function (ev) {
    ev.preventDefault();
    var fd = new FormData(form);
    var btn = form.querySelector("button");
    btn.disabled = true;
    try {
      await C.api("signup", {
        name: fd.get("name"), email: fd.get("email"), phone: fd.get("phone"), website: fd.get("website"),
        interests: fd.getAll("interests"), mode: fd.get("mode"),
      });
      form.hidden = true;
      C.say("msg", "Thank you. You are on the list, and the host will be in touch about upcoming sessions.", "ok");
    } catch (err) {
      C.say("msg", err.message, "bad");
      btn.disabled = false;
    }
  });
})();
