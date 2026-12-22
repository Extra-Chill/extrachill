/* global afterEach, beforeEach, expect, jest, test */

/**
 * External dependencies
 */
import fs from "fs";
import path from "path";

const script = fs.readFileSync(path.join(__dirname, "artist-claim.js"), "utf8");

const MARKUP = `
<div id="artist-claim" data-artist-claim data-artist-term-id="314"
  data-submit-url="/wp-json/extrachill/v1/artist-claims"
  data-nonce-url="/wp-admin/admin-ajax.php?action=rest-nonce">
  <form data-artist-claim-start method="post"><button class="button-secondary button-small" type="submit">Claim this artist</button></form>
  <form hidden data-artist-claim-form>
    <input type="url" name="evidence_url">
    <button class="button-primary button-small" type="submit">Submit claim</button>
  </form>
  <p class="notice notice-info" data-artist-claim-status hidden></p>
</div>`;

let fetchMock;

function load(search, loggedIn) {
  window.history.replaceState({}, "", `/artist/jabbawockeez/${search}`);
  document.body.className = loggedIn ? "logged-in" : "";
  document.body.innerHTML = MARKUP;
  new Function(script)();
}

function response(ok, body, status = 200) {
  return {
    ok,
    status,
    text: () => Promise.resolve(body),
    json: () => Promise.resolve(body),
  };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const form = () => document.querySelector("[data-artist-claim-form]");
const start = () => document.querySelector("[data-artist-claim-start]");
const status = () => document.querySelector("[data-artist-claim-status]");

beforeEach(() => {
  window.ecArtistClaim = {
    flag: "artist_claim",
    messages: {
      sending: "Sending…",
      submitted: "Claim #%d is pending review.",
      failed: "Failed.",
      login: "Log in to claim.",
    },
  };
  fetchMock = jest.fn();
  global.fetch = fetchMock;
});

afterEach(() => {
  delete global.fetch;
  delete window.ecArtistClaim;
});

test("the cached CTA stays put without the claim flag", () => {
  load("", true);
  expect(form().hidden).toBe(true);
  expect(start().hidden).toBe(false);
});

test("a logged-out return keeps the CTA instead of the form", () => {
  load("?artist_claim=1", false);
  expect(form().hidden).toBe(true);
});

test("a logged-in return opens the form and submits the claim with a fresh nonce", async () => {
  load("?artist_claim=1", true);
  expect(form().hidden).toBe(false);
  expect(start().hidden).toBe(true);

  fetchMock
    .mockResolvedValueOnce(response(true, "abcdef1234"))
    .mockResolvedValueOnce(response(true, { id: 42, status: "pending" }));
  form().querySelector("input").value = " https://jabbawockeez.com ";
  form().dispatchEvent(new Event("submit", { cancelable: true }));
  await flush();
  await flush();

  expect(fetchMock.mock.calls[0][0]).toBe(
    "/wp-admin/admin-ajax.php?action=rest-nonce",
  );
  const [url, request] = fetchMock.mock.calls[1];
  expect(url).toBe("/wp-json/extrachill/v1/artist-claims");
  expect(request.headers["X-WP-Nonce"]).toBe("abcdef1234");
  expect(JSON.parse(request.body)).toEqual({
    artist_term_id: 314,
    evidence_url: "https://jabbawockeez.com",
  });
  expect(form().hidden).toBe(true);
  expect(status().textContent).toBe("Claim #42 is pending review.");
  expect(status().classList.contains("notice-success")).toBe(true);
});

test("an expired session shows the login message without calling the ability", async () => {
  load("?artist_claim=1", true);
  fetchMock.mockResolvedValueOnce(response(true, "0"));
  form().dispatchEvent(new Event("submit", { cancelable: true }));
  await flush();
  await flush();

  expect(fetchMock).toHaveBeenCalledTimes(1);
  expect(status().textContent).toBe("Log in to claim.");
  expect(status().classList.contains("notice-error")).toBe(true);
  expect(form().querySelector("button").disabled).toBe(false);
});

test("a rejected claim shows the server message", async () => {
  load("?artist_claim=1", true);
  fetchMock
    .mockResolvedValueOnce(response(true, "abcdef1234"))
    .mockResolvedValueOnce(
      response(
        false,
        {
          code: "artist_claim_already_bound",
          message: "This artist is already claimed.",
        },
        409,
      ),
    );
  form().dispatchEvent(new Event("submit", { cancelable: true }));
  await flush();
  await flush();

  expect(status().textContent).toBe("This artist is already claimed.");
  expect(form().hidden).toBe(false);
});

const root = (termId) => `
<div id="artist-claim-${termId}" data-artist-claim data-artist-term-id="${termId}"
  data-submit-url="/wp-json/extrachill/v1/artist-claims"
  data-nonce-url="/wp-admin/admin-ajax.php?action=rest-nonce">
  <form data-artist-claim-start method="post"><button class="button-secondary button-small" type="submit">Claim</button></form>
  <form hidden data-artist-claim-form>
    <input type="url" name="evidence_url">
    <button class="button-primary button-small" type="submit">Submit claim</button>
  </form>
  <p class="notice notice-info" data-artist-claim-status hidden></p>
</div>`;

function loadMany(search, markup) {
  window.history.replaceState({}, "", `/events/some-show/${search}`);
  document.body.className = "logged-in";
  document.body.innerHTML = markup;
  new Function(script)();
}

const formFor = (id) =>
  document.querySelector(`#${id} [data-artist-claim-form]`);

test("an event page with several artists opens no form for an ambiguous return", () => {
  loadMany("?artist_claim=1", root(11) + root(22));
  expect(formFor("artist-claim-11").hidden).toBe(true);
  expect(formFor("artist-claim-22").hidden).toBe(true);
});

test("a return naming a term opens only that artist's form and claims it", async () => {
  loadMany("?artist_claim=22", root(11) + root(22));
  expect(formFor("artist-claim-11").hidden).toBe(true);
  expect(formFor("artist-claim-22").hidden).toBe(false);
  expect(
    document.querySelector("#artist-claim-22 [data-artist-claim-start]").hidden,
  ).toBe(true);

  fetchMock
    .mockResolvedValueOnce(response(true, "abcdef1234"))
    .mockResolvedValueOnce(response(true, { status: "pending" }));
  formFor("artist-claim-22").dispatchEvent(
    new Event("submit", { cancelable: true }),
  );
  await flush();
  await flush();

  expect(JSON.parse(fetchMock.mock.calls[1][1].body)).toEqual({
    artist_term_id: 22,
  });
});

test("the artist page's own #artist-claim root wins a plain return beside other roots", () => {
  loadMany("?artist_claim=1", root(11) + MARKUP);
  expect(formFor("artist-claim-11").hidden).toBe(true);
  expect(formFor("artist-claim").hidden).toBe(false);
});
