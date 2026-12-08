// Ticket-008 browser case (plan-evidence-integrity-locking): the real edit
// form's FormData, pressed-button intent and the rendered response states.
//
// Run against an isolated server (never the dev database):
//   ego-browser nodejs < tests/Browser/evidence-integrity-edit-form.js
// Inputs are read from /tmp/sakip-008-fixture.json (written by the tinker
// fixture step); the report is written to /tmp/sakip-008-browser.json.

const fs = await import("node:fs/promises");

const BASE = "http://127.0.0.1:8199";
const FIXTURE = "/tmp/sakip-008-fixture.json";
const REPORT = "/tmp/sakip-008-browser.json";
const EMAIL = "collector-008@example.test";
const PASSWORD = "Ticket008!browser";

const fixture = JSON.parse(await fs.readFile(FIXTURE, "utf8"));
const editPath = new URL(fixture.edit_url).pathname;
const showPath = new URL(fixture.show_url).pathname;

const task = await taskSpace("sakip ticket-008 edit form");
const page = task.page("p1");

async function login() {
  await page.goto(`${BASE}/login`);
  // A live collector session is redirected off /login before the form renders.
  if (! (await page.evaluate(() => location.pathname.startsWith("/login")))) return;
  await page.waitForSelector("loc=css:input[name=email]", { state: "visible" });
  await page.fill("loc=css:input[name=email]", EMAIL);
  await page.fill("loc=css:input[name=password]", PASSWORD);
  await page.click("loc=css:form button[type=submit]", { label: "submit the login form" });
  await page.waitForFunction(() => ! location.pathname.startsWith("/login"), undefined, { timeout: 20000 });
}

// Installs request capture that survives the handler's redirect by mirroring
// every recorded request into sessionStorage before it completes.
async function openEdit() {
  await page.goto(`${BASE}${editPath}`);
  await page.waitForSelector("loc=css:#dataCollectionForm", { state: "visible" });
  await page.evaluate(() => {
    sessionStorage.removeItem("__t008");
    const push = (record) => {
      const all = JSON.parse(sessionStorage.getItem("__t008") || "[]");
      all.push(record);
      sessionStorage.setItem("__t008", JSON.stringify(all));
    };
    const entries = (body) => {
      if (body instanceof FormData) {
        return [...body.entries()].map(([k, v]) => (v instanceof File ? `${k}=<File ${v.name}>` : `${k}=${v}`));
      }
      return typeof body === "string" ? body.slice(0, 600) : String(body);
    };
    const headersOf = (headers) => {
      const out = {};
      new Headers(headers || {}).forEach((value, key) => { out[key.toLowerCase()] = value; });
      return out;
    };
    const nativeFetch = window.fetch.bind(window);
    window.fetch = (input, init = {}) => {
      const url = typeof input === "string" ? input : input.url;
      return nativeFetch(input, init).then((response) => {
        const responseHeaders = {};
        response.headers.forEach((value, key) => { responseHeaders[key.toLowerCase()] = value; });
        return response.clone().text().then((text) => {
          push({ kind: "fetch", url, requestHeaders: headersOf(init.headers), entries: entries(init.body), status: response.status, responseHeaders, body: text.slice(0, 2000) });
          return response;
        });
      });
    };
    const { open, send } = XMLHttpRequest.prototype;
    XMLHttpRequest.prototype.open = function (method, url) {
      this.__url = url;
      return open.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function (body) {
      this.addEventListener("loadend", () => {
        const responseHeaders = {};
        (this.getAllResponseHeaders() || "").trim().split(/\r?\n/).forEach((line) => {
          const index = line.indexOf(":");
          if (index > 0) responseHeaders[line.slice(0, index).trim().toLowerCase()] = line.slice(index + 1).trim();
        });
        push({ kind: "xhr", url: this.__url, entries: entries(body), status: this.status, responseHeaders, body: String(this.responseText).slice(0, 2000) });
      });
      return send.apply(this, arguments);
    };
  });
}

async function captured() {
  await page.waitForFunction(() => (sessionStorage.getItem("__t008") || "[]").length > 2, undefined, { timeout: 15000 });
  return page.evaluate(() => JSON.parse(sessionStorage.getItem("__t008") || "[]"));
}

async function visibleOutcome() {
  await page.waitForTimeout(800);
  return page.evaluate(() => {
    const alert = document.getElementById("formAlert");
    const text = document.body.innerText;
    const stateLines = text.split(/\r?\n/).map((line) => line.trim()).filter((line) =>
      /berhasil|gagal|validasi|draft|draf|diajuk|pending|dibersihkan|cleanup|error|warning|peringatan/i.test(line));
    return {
      url: location.pathname,
      alert: alert ? alert.innerText.trim().slice(0, 400) : null,
      stateLines: [...new Set(stateLines)].slice(0, 12),
    };
  });
}

const report = { fixture: { record_id: fixture.record_id, editPath, showPath }, form: null, actions: [] };

await login();
await openEdit();

report.form = await page.evaluate(() => {
  const form = document.getElementById("dataCollectionForm");
  const controls = [...form.querySelectorAll("[name]")].map((el) => {
    const value = el.type === "file" || el.type === "password" ? "" : `=${String(el.value ?? "").slice(0, 50)}`;
    return `${el.tagName.toLowerCase()}[${el.type || "-"}][${el.name}]${value}`;
  });
  const buttons = [...form.querySelectorAll("button[type=submit]")].map((b) => `${b.name}=${b.value} :: ${b.textContent.trim()}`);
  const plain = [...new FormData(form).entries()].map(([k, v]) => (v instanceof File ? `${k}=<File>` : `${k}=${v}`));
  const achievement = [...document.querySelectorAll(".stat-label")].find((el) => el.textContent.trim() === "Pencapaian");
  return {
    action: form.getAttribute("action"), method: form.method, enctype: form.enctype,
    controls, submitButtons: buttons, formDataWithoutButton: plain,
    nonceScript: !!document.querySelector("script[nonce]"),
    achievementOnEdit: achievement ? achievement.nextElementSibling?.textContent.trim() : null,
  };
});

const buttonCount = report.form.submitButtons.length;
for (let index = 0; index < buttonCount; index += 1) {
  await openEdit();
  await page.evaluate((i) => document.querySelectorAll("#dataCollectionForm button[type=submit]")[i].click(), index);
  let requests;
  try {
    requests = await captured();
  } catch (error) {
    requests = [{ timedOut: true, message: String(error.message || error) }];
  }
  report.actions.push({ trigger: `button[${index}] ${report.form.submitButtons[index]}`, requests, outcome: await visibleOutcome() });
}

await openEdit();
await page.click("loc=css:#actual_value", { label: "focus the actual value field" });
await page.keyboard.press("Enter");
let enterRequests;
try {
  enterRequests = await captured();
} catch (error) {
  enterRequests = [{ timedOut: true, message: String(error.message || error) }];
}
report.actions.push({ trigger: "Enter key in #actual_value", requests: enterRequests, outcome: await visibleOutcome() });

// Contract reading of the observed transport (spec 4.6).
const names = (action) => (action.requests[0] && action.requests[0].entries) || [];
const header = (action, name) => action.requests[0] && action.requests[0].responseHeaders ? action.requests[0].responseHeaders[name] : undefined;

// A real multipart save carries one new upload next to the retained UUIDs.
await openEdit();
await page.evaluate(() => {
  const input = document.getElementById("evidence_files");
  const transfer = new DataTransfer();
  transfer.items.add(new File(["%PDF-1.4 ticket-008 upload"], "bukti-008.pdf", { type: "application/pdf" }));
  input.files = transfer.files;
  input.dispatchEvent(new Event("change", { bubbles: true }));
});
await page.evaluate(() => document.querySelector("#dataCollectionForm button[name=intent][value=save_draft]").click());
let uploadRequests;
try {
  uploadRequests = await captured();
} catch (error) {
  uploadRequests = [{ timedOut: true, message: String(error.message || error) }];
}
report.upload = { entries: uploadRequests[0].entries || [], status: uploadRequests[0].status, responseStatus: uploadRequests[0].responseHeaders && uploadRequests[0].responseHeaders["x-performance-data-status"], cleanup: uploadRequests[0].responseHeaders && uploadRequests[0].responseHeaders["x-evidence-cleanup"], outcome: await visibleOutcome() };

// Rendered response states. The server side of each contract is pinned by the
// Feature suites; here only the handler's consumption is observed, against a stub.
async function stubbedResponse(stub) {
  await openEdit();
  await page.evaluate((s) => {
    window.fetch = async () => new Response(JSON.stringify(s.body), { status: s.status, headers: s.headers });
  }, stub);
  await page.evaluate((intent) => document.querySelector(`#dataCollectionForm button[name=intent][value=${intent}]`).click(), stub.intent);
  await page.waitForFunction(() => {
    const alert = document.getElementById("formAlert");
    return (alert && !alert.classList.contains("d-none")) || location.search.includes("stub=");
  }, undefined, { timeout: 10000 });
  await page.waitForTimeout(500);
  return page.evaluate(() => {
    const alert = document.getElementById("formAlert");
    const link = alert ? alert.querySelector("a") : null;
    return {
      url: location.pathname + location.search,
      alertClass: alert ? alert.className : null,
      alert: alert ? alert.innerText.trim().slice(0, 400) : null,
      linkHref: link ? link.getAttribute("href") : null,
      buttonsEnabled: [...document.querySelectorAll("#dataCollectionForm button[type=submit]")].every((b) => !b.disabled),
    };
  });
}

const okHeaders = { "Content-Type": "application/json", "X-Performance-Data-Status": "draft", "X-Evidence-Cleanup": "pending" };
const okBody = { success: true, message: "Data kinerja berhasil diperbarui.", data: { redirect: "/sakip", performance_percentage: 150, validation_errors: ["Nilai pengukuran melebihi batas maksimum 100."] } };
report.states = {
  pendingCleanup: await stubbedResponse({ intent: "save_draft", status: 200, headers: okHeaders, body: okBody }),
  rejected422: await stubbedResponse({ intent: "submit", status: 422, headers: { "Content-Type": "application/json" }, body: { success: false, message: "Permintaan tidak valid.", errors: { actual_value: ["Nilai pengukuran wajib diisi."] } } }),
  forbidden403: await stubbedResponse({ intent: "submit", status: 403, headers: { "Content-Type": "application/json" }, body: { success: false, message: "This action is unauthorized." } }),
  failed500: await stubbedResponse({ intent: "submit", status: 500, headers: { "Content-Type": "application/json" }, body: { success: false, message: "Hasil penyimpanan tidak diketahui." } }),
  expired419: await stubbedResponse({ intent: "submit", status: 419, headers: { "Content-Type": "text/html" }, body: "<html>Page Expired</html>" }),
  submitted: await stubbedResponse({ intent: "submit", status: 200, headers: { "Content-Type": "application/json", "X-Performance-Data-Status": "submitted", "X-Evidence-Cleanup": "none" }, body: { success: true, message: "ok", data: { redirect: `${showPath}?stub=submitted`, performance_percentage: 100, validation_errors: [] } } }),
};
let body = null;
try { body = JSON.parse(report.actions[buttonCount - 1].requests[0].body); } catch { body = null; }

report.contract = {
  intentButtons: report.form.submitButtons.filter((b) => b.startsWith("intent=")),
  legacyStatusButtons: report.form.submitButtons.filter((b) => b.startsWith("status=")),
  multipartMarkerPresent: report.form.controls.some((c) => c.includes("[existing_files_present]")),
  retainedListControls: report.form.controls.filter((c) => c.includes("[existing_files[]]")),
  obsoleteControls: report.form.controls.filter((c) => /\[(status|delete_evidence\[\]|indicator_id|instansi_id|period|year|target_value)\]/.test(c)),
  achievementOnEdit: report.form.achievementOnEdit,
  enterKeyIntent: names(report.actions[report.actions.length - 1]).find((e) => /^(intent|status)=/.test(e)),
  lastButtonIntent: names(report.actions[buttonCount - 1]).find((e) => /^(intent|status)=/.test(e)),
  lastButtonResponseStatus: header(report.actions[buttonCount - 1], "x-performance-data-status"),
  lastButtonResponse: body ? { success: body.success, message: body.message, performance_percentage: body.data && body.data.performance_percentage, validation_errors: body.data && body.data.validation_errors, errors: body.errors || null } : null,
  lastButtonOutcome: report.actions[buttonCount - 1].outcome,
  uploadFileEntries: report.upload.entries.filter((e) => /^evidence_files/.test(e)),
  uploadResponseStatus: report.upload.responseStatus,
  states: report.states,
};

await fs.writeFile(REPORT, JSON.stringify(report, null, 2));
console.log(JSON.stringify({ spaceId: task.spaceId, report: REPORT, contract: report.contract }, null, 2));
