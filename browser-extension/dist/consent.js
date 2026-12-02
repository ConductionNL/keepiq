// browser-extension/src/passkey/consent.js
var params = new URLSearchParams(location.search);
var rp = params.get("rp") || "this site";
var op = params.get("op") || "get";
var id = params.get("id");
document.getElementById("title").textContent = op === "create" ? "Create a passkey?" : "Sign in with a passkey?";
document.getElementById("body").textContent = op === "create" ? `Create and store a new passkey for \u201C${rp}\u201D in your Doriath vault?` : `Use a passkey stored in your Doriath vault to sign in to \u201C${rp}\u201D?`;
function respond(allow) {
  chrome.runtime.sendMessage({ type: "passkey-consent-result", id, allow });
  window.close();
}
document.getElementById("allow").addEventListener("click", () => respond(true));
document.getElementById("deny").addEventListener("click", () => respond(false));
