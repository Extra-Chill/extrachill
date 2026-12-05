/* global afterEach, beforeEach, expect, jest, test */

/**
 * External dependencies
 */
import fs from "fs";
import path from "path";

const script = fs.readFileSync(path.join(__dirname, "artist-claim.js"), "utf8");

const MARKUP = `
<div id="artist-claim" data-artist-claim data-artist-term-id="314"
  data-abilities-url="/wp-json/wp-abilities/v1/abilities/extrachill/submit-artist-claim/run"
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
      submitted: "Claim submitted.",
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
    .mockResolvedValueOnce(response(true, { status: "pending" }));
  form().querySelector("input").value = " https://jabbawockeez.com ";
  form().dispatchEvent(new Event("submit", { cancelable: true }));
  await flush();
  await flush();

  expect(fetchMock.mock.calls[0][0]).toBe(
    "/wp-admin/admin-ajax.php?action=rest-nonce",
  );
  const [url, request] = fetchMock.mock.calls[1];
  expect(url).toBe(
    "/wp-json/wp-abilities/v1/abilities/extrachill/submit-artist-claim/run",
  );
  expect(request.headers["X-WP-Nonce"]).toBe("abcdef1234");
  expect(JSON.parse(request.body)).toEqual({
    input: { artist_term_id: 314, evidence_url: "https://jabbawockeez.com" },
  });
  expect(form().hidden).toBe(true);
  expect(status().textContent).toBe("Claim submitted.");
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
