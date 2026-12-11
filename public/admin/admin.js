(async function () {
  "use strict";
  var C = window.CrewCall;
  var esc = C.esc;
  var cfg, groups = [], contacts = [], current = null;

  function msg(text, kind) { C.say("msg", text, kind); }
  async function run(fn) {
    try { msg(""); return await fn(); } catch (err) {
      if (err.status === 401) return showLogin();
      msg(err.message, "bad");
    }
  }

  // ------------------------------------------------------------ login
  var headerMode = false, signOutUrl = "";
  function showLogin() {
    C.show("app", false);
    C.show("login", !headerMode);
    C.show("logout", !headerMode || !!signOutUrl);
    C.show("header-login", headerMode);
  }
  document.getElementById("login").addEventListener("submit", function (ev) {
    ev.preventDefault();
    var form = ev.target;
    run(async function () {
      var out = await C.api("login", { password: form.elements.password.value });
      form.reset();
      C.setCsrf(out.csrf);
      await start();
    });
  });
  document.getElementById("logout").addEventListener("click", function () {
    if (headerMode && signOutUrl) { window.location.href = signOutUrl; return; }
    run(async function () { await C.api("logout", {}); C.setCsrf(""); showLogin(); });
  });

  // ------------------------------------------------------------ tabs
  document.querySelectorAll("[data-tab]").forEach(function (b) {
    b.addEventListener("click", function () { openTab(b.dataset.tab); });
  });
  function openTab(name) {
    document.querySelectorAll("[data-tab]").forEach(function (b) { b.setAttribute("aria-selected", String(b.dataset.tab === name)); });
    document.querySelectorAll("[data-panel]").forEach(function (p) { p.hidden = p.dataset.panel !== name; });
    if (name === "sessions") return loadSessions();
    if (name === "contacts") return loadContacts();
    if (name === "groups") return loadGroups();
    if (name === "settings") return loadSettings();
  }

  // ------------------------------------------------------------ dialog helper
  var dlg = document.getElementById("dlg");
  var dlgForm = document.getElementById("dlg-form");
  function dialog(html, onSave) {
    dlgForm.innerHTML = html + '<div class="cc-row"><button type="submit" value="save">Save</button>' +
      '<button type="submit" value="cancel" class="cc-quiet" formnovalidate>Cancel</button></div>';
    dlgForm.onsubmit = function (ev) {
      if (ev.submitter && ev.submitter.value === "cancel") return;
      ev.preventDefault();
      run(async function () { await onSave(new FormData(dlgForm)); dlg.close(); });
    };
    dlg.showModal();
  }
  function showText(title, text) {
    dlgForm.innerHTML = "<h2>" + esc(title) + '</h2><pre class="cc-copy">' + esc(text) + "</pre>" +
      '<div class="cc-row"><button type="button" id="dlg-copy">Copy</button><button type="submit" class="cc-quiet">Close</button></div>';
    dlgForm.onsubmit = null;
    document.getElementById("dlg-copy").onclick = function () {
      navigator.clipboard.writeText(text).then(function () { msg("Copied.", "ok"); });
    };
    dlg.showModal();
  }

  function jobChecks(name, selected, ids) {
    return cfg.jobs.filter(function (j) { return !ids || ids.indexOf(j.id) >= 0; }).map(function (j) {
      return '<label class="cc-inline"><input type="checkbox" name="' + name + '" value="' + esc(j.id) + '"' +
        (selected.indexOf(j.id) >= 0 ? " checked" : "") + "> " + esc(j.label) + (j.required ? ' <span class="cc-pill">must fill</span>' : "") + "</label>";
    }).join("");
  }

  // ------------------------------------------------------------ sessions
  var statusPill = { draft: "", open: "cc-pill-ok", closed: "cc-pill-warn", cancelled: "cc-pill-bad" };

  async function loadSessions() {
    current = null;
    C.show("session-detail", false);
    C.show("session-list", true);
    var data = await C.api("sessions");
    var rows = data.sessions.map(function (s) {
      var sum = s.summary;
      return "<tr><td><a href=\"#\" data-open=\"" + s.id + "\">" + esc(s.title) + (s.number ? " #" + esc(s.number) : "") + "</a></td>" +
        "<td>" + esc(C.dateLong(s.date)) + "</td>" +
        '<td><span class="cc-pill ' + statusPill[s.status] + '">' + esc(s.status) + "</span></td>" +
        "<td>" + sum.yes + " yes · " + sum.maybe + " maybe" + (s.min_crew ? " · need " + s.min_crew : "") + "</td></tr>";
    }).join("");
    document.getElementById("session-list").innerHTML =
      '<div class="cc-row"><button type="button" id="session-new">New session</button></div>' +
      (rows ? '<div class="cc-table-wrap"><table><thead><tr><th>Session</th><th>Date</th><th>State</th><th>Answers</th></tr></thead><tbody>' + rows + "</tbody></table></div>"
        : '<p class="cc-muted">No sessions yet.</p>');
    document.getElementById("session-new").onclick = function () { editSession(null); };
    document.querySelectorAll("[data-open]").forEach(function (a) {
      a.onclick = function (ev) { ev.preventDefault(); run(function () { return openSession(+a.dataset.open); }); };
    });
  }

  function editSession(s) {
    var defaults = { title: (cfg.texts.session_title || "Operating Session"), number: "", date: "", doors: "", briefing: "", trains: "",
      end_time: "", capacity: 0, min_crew: 0, story: cfg.texts.story || "", status: "draft",
      jobs: cfg.jobs.map(function (j) { return j.id; }) };
    var v = s || defaults;
    var statuses = ["draft", "open", "closed", "cancelled"].map(function (x) {
      return '<option value="' + x + '"' + (v.status === x ? " selected" : "") + ">" + x + "</option>";
    }).join("");
    dialog(
      "<h2>" + (s ? "Edit session" : "New session") + "</h2>" +
      '<div class="cc-row"><label>Title <input type="text" name="title" required maxlength="120" value="' + esc(v.title) + '"></label>' +
      '<label>Number <input type="text" name="number" maxlength="20" value="' + esc(v.number) + '"></label></div>' +
      '<div class="cc-row"><label>Date <input type="date" name="date" required value="' + esc(v.date) + '"></label>' +
      '<label>State <select name="status">' + statuses + "</select></label></div>" +
      '<div class="cc-row"><label>Doors <input type="time" name="doors" value="' + esc(v.doors) + '"></label>' +
      '<label>Briefing <input type="time" name="briefing" value="' + esc(v.briefing) + '"></label>' +
      '<label>Trains <input type="time" name="trains" value="' + esc(v.trains) + '"></label>' +
      '<label>Ends <input type="time" name="end_time" value="' + esc(v.end_time) + '"></label></div>' +
      '<div class="cc-row"><label>Seats (0 = no limit) <input type="number" min="0" name="capacity" value="' + esc(v.capacity) + '"></label>' +
      '<label>Minimum crew to run <input type="number" min="0" name="min_crew" value="' + esc(v.min_crew) + '"></label></div>' +
      "<fieldset><legend>Jobs offered</legend>" + jobChecks("jobs", v.jobs) + "</fieldset>" +
      '<label>Story for the invitation <textarea name="story" maxlength="8000">' + esc(v.story) + "</textarea></label>" +
      '<p class="cc-muted">Guests can answer only while the state is <b>open</b>. Draft links do not work yet.</p>',
      async function (fd) {
        var body = { title: fd.get("title"), number: fd.get("number"), date: fd.get("date"), doors: fd.get("doors"),
          briefing: fd.get("briefing"), trains: fd.get("trains"), end_time: fd.get("end_time"), capacity: fd.get("capacity"),
          min_crew: fd.get("min_crew"), story: fd.get("story"), status: fd.get("status"), jobs: fd.getAll("jobs") };
        if (s) body.id = s.id;
        var out = await C.api("session_save", body);
        renderSession(out);
      });
  }

  async function openSession(id) {
    renderSession(await C.api("session_detail", { id: id }, { get: true }));
  }

  function rsvpLink(s) {
    return new URL(C.base + "rsvp.html?t=" + encodeURIComponent(s.token), location.href).href;
  }

  function renderSession(data) {
    current = data;
    var s = data.session, sum = data.summary;
    C.show("session-list", false);
    C.show("session-detail", true);
    var jobOpts = function (sel) {
      return '<option value="">—</option>' + s.jobs.map(function (id) {
        return '<option value="' + esc(id) + '"' + (sel === id ? " selected" : "") + ">" + esc(C.jobLabel(id)) + "</option>";
      }).join("");
    };
    var jobById = {};
    cfg.jobs.forEach(function (j) { jobById[j.id] = j; });
    // A VPN invite is needed for a job that always needs one, or a remote guest on a job that allows remote.
    var needsVpn = function (r) {
      var j = jobById[r.assigned_job];
      return !!j && (j.needs_vpn || (r.mode === "remote" && j.remote_ok));
    };
    var rows = data.rsvps.map(function (r) {
      var remoteLink = cfg.remote_admin_url && needsVpn(r)
        ? ' <a href="' + esc(cfg.remote_admin_url) + '" target="_blank" rel="noopener">make VPN invite</a>' : "";
      return "<tr><td>" + esc(r.name) + '<br><span class="cc-muted">' + esc(r.email) + (r.phone ? " · " + esc(r.phone) : "") + "</span></td>" +
        '<td><span class="cc-pill ' + (r.answer === "yes" ? "cc-pill-ok" : r.answer === "no" ? "cc-pill-bad" : "cc-pill-warn") + '">' + esc(r.answer) + "</span>" +
        (r.mode === "remote" ? ' <span class="cc-pill">remote</span>' : "") + "</td>" +
        "<td>" + esc(r.jobs.map(C.jobLabel).join(", ")) + "</td>" +
        '<td><select data-assign="' + r.id + '"' + (r.answer !== "yes" ? " disabled" : "") + ">" + jobOpts(r.assigned_job) + "</select>" + remoteLink + "</td>" +
        "<td>" + esc(r.note) + "</td>" +
        '<td><button type="button" class="cc-quiet" data-del="' + r.id + '" title="Remove this answer">✕</button></td></tr>';
    }).join("");
    var answered = data.rsvps.map(function (r) { return r.contact_id; });
    var contactOpts = contacts.filter(function (c) { return answered.indexOf(c.id) < 0; }).map(function (c) {
      return '<option value="' + c.id + '">' + esc(c.name) + " (" + esc(c.email) + ")</option>";
    }).join("");
    var open = sum.open_required_jobs.map(C.jobLabel);
    var crewPill = s.min_crew ? '<span class="cc-pill ' + (sum.enough_crew ? "cc-pill-ok" : "cc-pill-bad") + '">' +
      (sum.enough_crew ? "enough crew" : "short " + (sum.min_crew - sum.yes)) + "</span>" : "";
    var html =
      '<div class="cc-row"><button type="button" class="cc-quiet" id="back">← All sessions</button></div>' +
      "<h2>" + esc(s.title) + (s.number ? " #" + esc(s.number) : "") + ' <span class="cc-pill ' + statusPill[s.status] + '">' + esc(s.status) + "</span></h2>" +
      "<p>" + esc(C.dateLong(s.date)) + (s.doors ? " · doors " + esc(C.time12(s.doors)) : "") + (s.trains ? " · trains " + esc(C.time12(s.trains)) : "") + "</p>" +
      '<div class="cc-card cc-stats"><div><b>' + sum.yes + "</b>yes</div><div><b>" + sum.maybe + "</b>maybe</div><div><b>" + sum.no + "</b>no</div>" +
      "<div><b>" + sum.remote + "</b>remote</div>" + (s.capacity ? "<div><b>" + s.capacity + "</b>seats</div>" : "") +
      "<div class=\"cc-flags\">" + crewPill + (open.length ? ' <span class="cc-pill cc-pill-warn">to fill: ' + esc(open.join(", ")) + "</span>" : "") + "</div></div>" +
      '<div class="cc-row"><button type="button" id="edit">Edit session</button>' +
      '<button type="button" class="cc-quiet" id="copy-link">Copy answer link</button>' +
      '<button type="button" class="cc-quiet" id="invite">Invitation text</button>' +
      '<a class="cc-button" href="' + esc(C.base + "api.php?a=roster_csv&id=" + s.id) + '">Roster CSV</a>' +
      '<button type="button" class="cc-danger" id="delete">Delete</button></div>' +
      (s.status === "draft" ? '<p class="cc-muted">This session is a draft: set it to open before sending the link.</p>' : "") +
      '<h3>Answers</h3><div class="cc-table-wrap"><table><thead><tr><th>Who</th><th>Answer</th><th>Wants</th><th>Job</th><th>Note</th><th></th></tr></thead><tbody>' +
      (rows || '<tr><td colspan="6" class="cc-muted">No answers yet.</td></tr>') + "</tbody></table></div>" +
      '<form id="add-answer" class="cc-row"><label>Record an answer for <select name="contact_id" required><option value="">Pick a contact</option>' + contactOpts + "</select></label>" +
      '<label>Answer <select name="answer"><option>yes</option><option>maybe</option><option>no</option></select></label>' +
      '<label>Where <select name="mode"><option value="in_person">at the layout</option><option value="remote">remote</option></select></label>' +
      "<button type=\"submit\">Add</button></form>";
    var box = document.getElementById("session-detail");
    box.innerHTML = html;
    document.getElementById("back").onclick = function () { run(loadSessions); };
    document.getElementById("edit").onclick = function () { editSession(s); };
    document.getElementById("copy-link").onclick = function () {
      navigator.clipboard.writeText(rsvpLink(s)).then(function () { msg("Answer link copied.", "ok"); });
    };
    document.getElementById("invite").onclick = function () {
      var v = C.sessionValues(s, rsvpLink(s));
      showText("Invitation", C.fill(cfg.texts.invite_subject, v) + "\n\n" + C.fill(cfg.texts.invite_body, v));
    };
    document.getElementById("delete").onclick = function () {
      dialog("<h2>Delete this session?</h2><p>Its answers are deleted too. This cannot be undone.</p>", async function () {
        await C.api("session_delete", { id: s.id });
        await loadSessions();
      });
    };
    box.querySelectorAll("[data-assign]").forEach(function (sel) {
      sel.onchange = function () { run(async function () { renderSession(await C.api("assign", { rsvp_id: +sel.dataset.assign, job: sel.value })); }); };
    });
    box.querySelectorAll("[data-del]").forEach(function (b) {
      b.onclick = function () { run(async function () { renderSession(await C.api("rsvp_delete", { rsvp_id: +b.dataset.del })); }); };
    });
    document.getElementById("add-answer").onsubmit = function (ev) {
      ev.preventDefault();
      var fd = new FormData(ev.target);
      run(async function () {
        renderSession(await C.api("rsvp_admin", { session_id: s.id, contact_id: +fd.get("contact_id"), answer: fd.get("answer"), mode: fd.get("mode") }));
      });
    };
  }

  // ------------------------------------------------------------ contacts
  async function loadContacts() {
    groups = (await C.api("groups")).groups;
    contacts = (await C.api("contacts")).contacts;
    var sel = document.getElementById("contact-group");
    var keep = sel.value;
    sel.innerHTML = '<option value="">Everyone</option>' + groups.map(function (g) {
      return '<option value="' + g.id + '">' + esc(g.name) + " (" + g.members + ")</option>";
    }).join("");
    sel.value = keep;
    renderContacts();
  }
  function groupName(id) {
    var g = groups.find(function (x) { return x.id === id; });
    return g ? g.name : "";
  }
  function renderContacts() {
    var gid = +document.getElementById("contact-group").value || 0;
    var list = contacts.filter(function (c) { return !gid || c.group_ids.indexOf(gid) >= 0; });
    document.getElementById("contact-table").innerHTML =
      "<thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Groups</th><th>Interested in</th><th>From</th></tr></thead><tbody>" +
      (list.map(function (c) {
        return '<tr><td><a href="#" data-contact="' + c.id + '">' + esc(c.name) + "</a>" + (c.unsubscribed ? ' <span class="cc-pill cc-pill-bad">no mail</span>' : "") + "</td>" +
          "<td>" + esc(c.email) + "</td><td>" + esc(c.phone) + "</td>" +
          "<td>" + esc(c.group_ids.map(groupName).join(", ")) + "</td>" +
          "<td>" + esc(c.interests.map(C.jobLabel).join(", ")) + (c.mode === "remote" ? ' <span class="cc-pill">remote</span>' : "") + "</td>" +
          "<td>" + esc(c.source) + "</td></tr>";
      }).join("") || '<tr><td colspan="6" class="cc-muted">Nobody here yet.</td></tr>') + "</tbody>";
    document.querySelectorAll("[data-contact]").forEach(function (a) {
      a.onclick = function (ev) {
        ev.preventDefault();
        editContact(contacts.find(function (c) { return c.id === +a.dataset.contact; }));
      };
    });
  }
  document.getElementById("contact-group").onchange = renderContacts;
  document.getElementById("contact-new").onclick = function () { editContact(null); };
  document.getElementById("contact-emails").onclick = function () {
    var gid = +document.getElementById("contact-group").value || 0;
    if (!gid) return msg("Pick a group first.", "bad");
    run(async function () {
      var list = (await C.api("emails", { group_id: gid }, { get: true })).emails;
      showText("Addresses in " + groupName(gid) + " (" + list.length + ")", list.map(function (e) { return e.email; }).join(", "));
    });
  };

  function editContact(c) {
    var def = groups.find(function (g) { return g.is_default; });
    var v = c || { name: "", email: "", phone: "", interests: [], mode: "in_person", group_ids: def ? [def.id] : [], unsubscribed: 0 };
    var groupBoxes = groups.map(function (g) {
      return '<label class="cc-inline"><input type="checkbox" name="group_ids" value="' + g.id + '"' + (v.group_ids.indexOf(g.id) >= 0 ? " checked" : "") + "> " + esc(g.name) + "</label>";
    }).join("");
    dialog(
      "<h2>" + (c ? "Edit contact" : "Add a contact") + "</h2>" +
      '<label>Name <input type="text" name="name" required maxlength="80" value="' + esc(v.name) + '"></label>' +
      '<label>Email <input type="email" name="email" required maxlength="254" value="' + esc(v.email) + '"></label>' +
      '<label>Phone <input type="tel" name="phone" maxlength="40" value="' + esc(v.phone) + '"></label>' +
      "<fieldset><legend>Groups</legend>" + groupBoxes + "</fieldset>" +
      "<fieldset><legend>Interested in</legend>" + jobChecks("interests", v.interests) + "</fieldset>" +
      '<label>Usually joins <select name="mode"><option value="in_person">at the layout</option><option value="remote"' + (v.mode === "remote" ? " selected" : "") + ">remote</option></select></label>" +
      '<label class="cc-inline"><input type="checkbox" name="unsubscribed" value="1"' + (v.unsubscribed ? " checked" : "") + "> Does not want mail</label>" +
      (c ? '<p><button type="button" class="cc-danger" id="contact-delete">Delete this contact</button></p>' : ""),
      async function (fd) {
        var body = { name: fd.get("name"), email: fd.get("email"), phone: fd.get("phone"), mode: fd.get("mode"),
          interests: fd.getAll("interests"), group_ids: fd.getAll("group_ids").map(Number), unsubscribed: !!fd.get("unsubscribed") };
        if (c) body.id = c.id;
        contacts = (await C.api("contact_save", body)).contacts;
        await loadContacts();
      });
    var del = document.getElementById("contact-delete");
    if (del) del.onclick = function () {
      run(async function () {
        contacts = (await C.api("contact_delete", { id: c.id })).contacts;
        dlg.close();
        await loadContacts();
      });
    };
  }

  // ------------------------------------------------------------ groups
  async function loadGroups() {
    groups = (await C.api("groups")).groups;
    document.getElementById("group-list").innerHTML = groups.map(function (g) {
      return '<li class="cc-card"><span><b>' + esc(g.name) + "</b> · " + g.members + " " + (g.members === 1 ? "person" : "people") +
        (g.is_default ? ' <span class="cc-pill">sign-ups join here</span>' : "") + "</span><span>" +
        '<button type="button" class="cc-quiet" data-rename="' + g.id + '">Rename</button>' +
        (g.is_default ? "" : ' <button type="button" class="cc-danger" data-gdel="' + g.id + '">Delete</button>') + "</span></li>";
    }).join("");
    document.querySelectorAll("[data-rename]").forEach(function (b) {
      var g = groups.find(function (x) { return x.id === +b.dataset.rename; });
      b.onclick = function () {
        dialog('<h2>Rename group</h2><label>Name <input type="text" name="name" required maxlength="60" value="' + esc(g.name) + '"></label>',
          async function (fd) { await C.api("group_save", { id: g.id, name: fd.get("name") }); await loadGroups(); });
      };
    });
    document.querySelectorAll("[data-gdel]").forEach(function (b) {
      b.onclick = function () {
        dialog("<h2>Delete this group?</h2><p>The people stay; only the group goes.</p>",
          async function () { await C.api("group_delete", { id: +b.dataset.gdel }); await loadGroups(); });
      };
    });
  }
  document.getElementById("group-form").onsubmit = function (ev) {
    ev.preventDefault();
    var form = ev.target;
    run(async function () { await C.api("group_save", { name: form.elements.name.value }); form.reset(); await loadGroups(); });
  };

  // ------------------------------------------------------------ sign-up setting
  async function loadSettings() {
    var s = await C.api("settings");
    groups = (await C.api("groups")).groups;
    var def = groups.find(function (g) { return g.is_default; });
    document.getElementById("signup-state").textContent = s.signup_open ? "open" : "closed";
    document.getElementById("default-group").textContent = def ? def.name : "";
    var link = document.getElementById("signup-link");
    link.textContent = new URL(link.getAttribute("href"), location.href).href;
    var btn = document.getElementById("signup-toggle");
    btn.textContent = s.signup_open ? "Close sign-up" : "Open sign-up";
    btn.onclick = function () { run(async function () { await C.api("set_signup", { open: !s.signup_open }); await loadSettings(); }); };
  }

  // ------------------------------------------------------------ start
  async function start() {
    C.show("login", false);
    C.show("app", true);
    contacts = (await C.api("contacts")).contacts;
    groups = (await C.api("groups")).groups;
    openTab("sessions");
  }

  await run(async function () {
    cfg = await C.loadConfig();
    document.querySelectorAll("[data-fill=name]").forEach(function (el) { el.textContent = cfg.name; });
    var who = await C.api("whoami");
    headerMode = who.mode === "header";
    signOutUrl = who.sign_out_url || "";
    C.show("logout", !headerMode || !!signOutUrl);
    if (!who.admin) return showLogin();
    C.setCsrf(who.csrf);
    await start();
  });
})();
