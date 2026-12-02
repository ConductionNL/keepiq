"use strict";
(() => {
  // browser-extension/src/content/content-script.js
  var USERNAME_SELECTORS = [
    'input[autocomplete="username"]',
    'input[autocomplete="email"]',
    'input[type="email"]',
    'input[name*="user" i]',
    'input[name*="email" i]',
    'input[id*="user" i]',
    'input[id*="email" i]'
  ];
  var PASSWORD_SELECTORS = [
    'input[type="password"]',
    'input[autocomplete="current-password"]'
  ];
  var OTP_SELECTORS = [
    'input[autocomplete="one-time-code"]',
    'input[name*="otp" i]',
    'input[name*="totp" i]',
    'input[id*="otp" i]',
    'input[inputmode="numeric"][maxlength="6"]'
  ];
  function visible(el) {
    if (!el || el.disabled || el.readOnly) return false;
    const rect = el.getBoundingClientRect();
    if (rect.width === 0 && rect.height === 0) return false;
    const style = getComputedStyle(el);
    return style.visibility !== "hidden" && style.display !== "none";
  }
  function firstVisible(selectors) {
    for (const sel of selectors) {
      for (const el of document.querySelectorAll(sel)) {
        if (visible(el)) return el;
      }
    }
    return null;
  }
  function detectLoginFields() {
    const password = firstVisible(PASSWORD_SELECTORS);
    let username = firstVisible(USERNAME_SELECTORS);
    if (!username && password) {
      const inputs = Array.from(document.querySelectorAll("input"));
      const pwIndex = inputs.indexOf(password);
      for (let i = pwIndex - 1; i >= 0; i--) {
        const t = (inputs[i].type || "text").toLowerCase();
        if ((t === "text" || t === "email" || t === "tel") && visible(inputs[i])) {
          username = inputs[i];
          break;
        }
      }
    }
    return { username, password };
  }
  function setValue(el, value) {
    if (!el) return;
    const proto = Object.getPrototypeOf(el);
    const setter = Object.getOwnPropertyDescriptor(proto, "value")?.set;
    if (setter) {
      setter.call(el, value);
    } else {
      el.value = value;
    }
    el.dispatchEvent(new Event("input", { bubbles: true }));
    el.dispatchEvent(new Event("change", { bubbles: true }));
  }
  function fillCredential({ login, secret }) {
    const { username, password } = detectLoginFields();
    let filled = false;
    if (username && login) {
      username.focus();
      setValue(username, login);
      filled = true;
    }
    if (password && secret) {
      password.focus();
      setValue(password, secret);
      filled = true;
    }
    return filled;
  }
  function fillOtp(code) {
    const field = firstVisible(OTP_SELECTORS);
    if (!field) return false;
    field.focus();
    setValue(field, code);
    return true;
  }
  function reportHasLoginForm() {
    const { username, password } = detectLoginFields();
    return { hasPassword: !!password, hasUsername: !!username, hasOtp: !!firstVisible(OTP_SELECTORS) };
  }
  function attachSubmitCapture() {
    document.addEventListener("submit", onSubmit, true);
    document.addEventListener("keydown", (e) => {
      if (e.key === "Enter") captureCurrent();
    }, true);
  }
  function onSubmit() {
    captureCurrent();
  }
  function captureCurrent() {
    const { username, password } = detectLoginFields();
    if (!password || !password.value) return;
    try {
      chrome.runtime.sendMessage({
        type: "capture-credential",
        payload: {
          host: location.hostname,
          url: location.origin,
          login: username ? username.value : "",
          secret: password.value
        }
      });
    } catch {
    }
  }
  chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
    switch (msg?.type) {
      case "detect-login":
        sendResponse(reportHasLoginForm());
        return true;
      case "fill-credential":
        sendResponse({ filled: fillCredential(msg.payload) });
        return true;
      case "fill-otp":
        sendResponse({ filled: fillOtp(msg.payload?.code) });
        return true;
      default:
        return false;
    }
  });
  attachSubmitCapture();
  function injectShim() {
    try {
      const s = document.createElement("script");
      s.src = chrome.runtime.getURL("inpage-shim.js");
      s.onload = () => s.remove();
      (document.head || document.documentElement).appendChild(s);
    } catch {
    }
  }
  window.addEventListener("message", async (event) => {
    if (event.source !== window) return;
    const data = event.data;
    if (!data || data.__doriath !== "request") return;
    const type = data.op === "create" ? "webauthn-create" : "webauthn-get";
    try {
      const res = await chrome.runtime.sendMessage({ type, payload: { options: data.options, origin: data.origin } });
      window.postMessage({ __doriath: "response", id: data.id, ...res || { error: "no-response" } }, event.origin);
    } catch (e) {
      window.postMessage({ __doriath: "response", id: data.id, error: e.message || String(e) }, event.origin);
    }
  });
  if (window.top === window) {
    injectShim();
  }
})();
