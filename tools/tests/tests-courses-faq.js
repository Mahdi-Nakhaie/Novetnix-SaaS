/* Behavioural check for the Courses page's exclusive FAQ.
 *
 * This is a unit test, not a browser: the script is evaluated against a small
 * hand-written stand-in for the handful of DOM members it touches, so the
 * single-open rule is proven rather than read. Run with `node`.
 */
"use strict";
const fs = require("fs");
const path = require("path");

const file = path.join(__dirname, "..", "..", "public", "assets", "courses.js");
const source = fs.readFileSync(file, "utf8");

let pass = 0;
let fail = 0;
function ok(condition, label) {
  if (condition) { pass++; console.log("  ok  " + label); }
  else { fail++; console.log("  FAIL " + label); }
}

function fakeSummary() {
  return { attrs: {}, setAttribute: function (name, value) { this.attrs[name] = String(value); } };
}

function fakeItem() {
  const listeners = {};
  const summary = fakeSummary();
  return {
    open: false,
    summary: summary,
    addEventListener: function (name, fn) { (listeners[name] = listeners[name] || []).push(fn); },
    querySelector: function (selector) { return selector === "summary" ? summary : null; },
    fire: function (name) { (listeners[name] || []).forEach(function (fn) { fn(); }); }
  };
}

const items = [fakeItem(), fakeItem(), fakeItem()];
const faq = {
  querySelectorAll: function (selector) { return selector === "[data-faq-item]" ? items : []; }
};

function classList() {
  const set = new Set();
  return {
    add: function (name) { set.add(name); },
    remove: function (name) { set.delete(name); },
    has: function (name) { return set.has(name); }
  };
}

const root = {
  classList: classList(),
  querySelectorAll: function () { return []; },
  querySelector: function (selector) {
    if (selector === "[data-faq]") return faq;
    return null;
  }
};

global.window = {
  matchMedia: function () { return { matches: true }; },
  setTimeout: function () {},
  clearTimeout: function () {},
  history: { replaceState: function () {} },
  location: { assign: function () {} }
};
global.document = {
  querySelector: function () { return root; },
  querySelectorAll: function () { return []; },
  addEventListener: function () {}
};

new Function(source)();

function open(item) {
  item.open = true;
  item.fire("toggle");
}

console.log("the FAQ keeps one shared open value");
ok(items.every(function (item) { return item.summary.attrs["aria-expanded"] === "false"; }), "every question starts collapsed and says so");

open(items[0]);
ok(items[0].open === true, "the first question opens");
ok(items[0].summary.attrs["aria-expanded"] === "true", "the open question reports aria-expanded=true");

open(items[1]);
ok(items[0].open === false, "opening the second question closes the first");
ok(items[1].open === true, "the second question is the open one");
ok(items[2].open === false, "the third question stays closed");

open(items[2]);
ok(items[0].open === false && items[1].open === false, "opening a third question closes both others");
ok(items[2].open === true, "only the last opened question remains open");

items[2].open = false;
items[2].fire("toggle");
ok(items.every(function (item) { return item.open === false; }), "clicking the open question closes it");
ok(items.every(function (item) { return item.summary.attrs["aria-expanded"] === "false"; }), "all headers report collapsed again");

open(items[1]);
ok(items.filter(function (item) { return item.open; }).length === 1, "never more than one answer is open at a time");

console.log("\n----------------------------------------");
console.log(pass + " passed, " + fail + " failed");
process.exit(fail ? 1 : 0);
