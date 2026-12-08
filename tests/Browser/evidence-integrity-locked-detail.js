// Ticket-010 browser case for authorized locked-record details.
// Run against an isolated server, never the development database:
//   ego-browser nodejs < tests/Browser/evidence-integrity-locked-detail.js
// Fixture: /tmp/sakip-t010-fixture.json
// Report: /tmp/sakip-t010-browser.json

const fs = await import("node:fs/promises");

const BASE = "http://127.0.0.1:8199";
const FIXTURE = "/tmp/sakip-t010-fixture.json";
const REPORT = "/tmp/sakip-t010-browser.json";
const LOCK_COPY = "Data terkunci; perubahan tidak diizinkan.";
const SPACE_NAME = "sakip ticket-010 locked detail";

const fixture = JSON.parse(await fs.readFile(FIXTURE, "utf8"));
const existingSpace = (await listTaskSpaces()).find((space) =>
  space.name === SPACE_NAME && space.ownership === "agent");
const task = existingSpace ? await taskSpace(existingSpace.id) : await taskSpace(SPACE_NAME);
const page = task.page("p1");

async function login(credentials) {
  await page.goto(`${BASE}/login`);
  if (! (await page.evaluate(() => location.pathname === "/login"))) return;

  await page.waitForSelector("loc=css:input[name=email]", { state: "visible" });
  await page.fill("loc=css:input[name=email]", credentials.email);
  await page.fill("loc=css:input[name=password]", credentials.password);
  await page.click("loc=css:form button[type=submit]", { label: "submit test login form" });
  await page.waitForFunction(() => location.pathname !== "/login", undefined, { timeout: 20000 });
}

async function logout() {
  await page.evaluate(async () => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    await fetch("/logout", {
      method: "POST",
      headers: { "X-CSRF-TOKEN": token, "X-Requested-With": "XMLHttpRequest" },
    });
  });
  await page.goto(`${BASE}/login`);
  await page.waitForSelector("loc=css:input[name=email]", { state: "visible" });
}

async function ensureLoggedOut() {
  await page.goto(`${BASE}/login`);
  if (await page.evaluate(() => location.pathname !== "/login")) await logout();
  await page.waitForSelector("loc=css:input[name=email]", { state: "visible" });
}

async function inspect(actor, status, expectedWithdrawal) {
  const record = fixture.records[status];
  await page.goto(`${BASE}${record.show_path}`);
  await page.waitForSelector("loc=css:.page-header-title", { state: "visible" });

  const result = await page.evaluate(({ showPath, expectedStatus }) => {
    const currentPath = location.pathname;
    const recordPath = showPath;
    const forms = [...document.querySelectorAll("form[action]")].map((form) => {
      const override = form.querySelector('input[name="_method"]')?.value;
      return {
        path: new URL(form.action, location.href).pathname,
        method: (override || form.method).toUpperCase(),
      };
    });
    const editLinks = [...document.querySelectorAll("a[href]")].filter((link) =>
      new URL(link.href, location.href).pathname === `${recordPath}/edit`);
    const evidenceCard = [...document.querySelectorAll(".modern-card")].find((card) =>
      card.querySelector(".card-title")?.textContent.trim() === "Dokumen Bukti");
    const evidenceNames = evidenceCard
      ? [...evidenceCard.querySelectorAll("p.fw-bold")].map((item) => item.textContent.trim())
      : [];
    const evidenceLinks = evidenceCard
      ? [...evidenceCard.querySelectorAll("a[href]")].map((link) => ({
          label: link.textContent.trim(),
          path: new URL(link.href, location.href).pathname,
        }))
      : [];
    const ordinaryForms = forms.filter(({ path, method }) =>
      (path === recordPath && method === "DELETE")
      || path === `${recordPath}/validate`
      || path === `${recordPath}/reject`);
    const withdrawalPath = `${recordPath}/withdraw`;
    const body = document.body.innerText;

    return {
      currentPath,
      expectedStatus,
      lockCopyVisible: body.includes("Data terkunci; perubahan tidak diizinkan."),
      editControlCount: editLinks.length,
      ordinaryForms: ordinaryForms.map(({ path, method }) => `${method} ${path}`),
      withdrawalVisible: forms.some(({ path }) => path === withdrawalPath),
      evidenceNames,
      evidenceLinks,
      hasEditForm: document.querySelector("#dataCollectionForm") !== null,
      viewportWidth: document.documentElement.clientWidth,
      horizontalOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
    };
  }, { showPath: record.show_path, expectedStatus: status });

  return {
    actor,
    status,
    ...result,
    expectedWithdrawal,
    passed: result.lockCopyVisible
      && result.editControlCount === 0
      && result.ordinaryForms.length === 0
      && result.withdrawalVisible === expectedWithdrawal
      && result.evidenceNames.length > 0
      && result.evidenceLinks.length === result.evidenceNames.length * 2
      && !result.hasEditForm,
  };
}

const report = {
  environment: "isolated SQLite with artisan serve on loopback",
  cases: [],
};

await ensureLoggedOut();
await login(fixture.collector);
report.firstPageSnapshot = (await page.snapshot()).slice(0, 2500);

for (const status of ["submitted", "validated", "approved"]) {
  report.cases.push(await inspect(
    "collector",
    status,
    status === "submitted",
  ));
}

await page.cdp("Emulation.setDeviceMetricsOverride", {
  width: 390,
  height: 844,
  deviceScaleFactor: 1,
  mobile: true,
});
report.cases.push(await inspect("collector", "submitted", true));
await page.cdp("Emulation.clearDeviceMetricsOverride", {});

await logout();
await login(fixture.super_admin);

for (const status of ["submitted", "validated", "approved"]) {
  report.cases.push(await inspect("super-admin", status, false));
}

report.passed = report.cases.every((item) => item.passed);
// Keep shared-shell overflow visible without making it a Ticket-010 acceptance gate.
report.mobileOverflowDiagnostics = {
  noHorizontalOverflow: report.cases.every((item) => !item.horizontalOverflow),
  affectedCases: report.cases
    .filter((item) => item.horizontalOverflow)
    .map(({ actor, status, viewportWidth }) => ({ actor, status, viewportWidth })),
};
await fs.writeFile(REPORT, JSON.stringify(report, null, 2));

console.log(JSON.stringify({
  spaceId: task.spaceId,
  report: REPORT,
  passed: report.passed,
  mobileOverflowDiagnostics: report.mobileOverflowDiagnostics,
  cases: report.cases.map(({ actor, status, lockCopyVisible, ordinaryForms, withdrawalVisible, evidenceNames, evidenceLinks, viewportWidth, horizontalOverflow, passed }) => ({
    actor,
    status,
    lockCopyVisible,
    ordinaryForms,
    withdrawalVisible,
    evidenceNames,
    evidenceLinkCount: evidenceLinks.length,
    viewportWidth,
    horizontalOverflow,
    passed,
  })),
}, null, 2));

if (!report.passed) throw new Error("Ticket-010 locked detail browser checks failed.");
