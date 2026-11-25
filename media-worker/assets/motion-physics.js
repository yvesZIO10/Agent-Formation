/**
 * Deterministic closed-form motion physics for HyperFrames `seek(sec)` compositions.
 * Inspired by studio/agency motion craft: zero timers, zero CSS transitions, zero state
 * carried between frames — every position, scale, morph, and liquid edge is a pure function of `t`.
 *
 * Exposes `window.Motion`:
 *   - Motion.spring(elapsedSec, { stiffness, damping, mass }) -> 0..1 (closed-form step response)
 *   - Motion.multiSpring(tSec, [{ t, v }], opts) -> continuous value morphing across any number of states
 *   - Motion.dualSpring(tSec, tStart, a, b, fastOpts, slowOpts) -> { lead, trail } for liquid stretch
 *   - Motion.remap(t, t0, t1, y0, y1, ease)
 *   - Motion.lerp(a, b, p), Motion.clamp01(x), Motion.smoothstep(x)
 *   - Motion.easeOutExpo(p), Motion.easeInOutCubic(p), Motion.easeOutQuint(p)
 */
(function (global) {
  'use strict';

  function clamp01(x) {
    return x < 0 ? 0 : x > 1 ? 1 : x;
  }

  function lerp(a, b, p) {
    return a + (b - a) * p;
  }

  function smoothstep(x) {
    var p = clamp01(x);
    return p * p * (3 - 2 * p);
  }

  function easeOutExpo(p) {
    p = clamp01(p);
    return p === 1 ? 1 : 1 - Math.pow(2, -10 * p);
  }

  function easeOutQuint(p) {
    p = clamp01(p);
    return 1 - Math.pow(1 - p, 5);
  }

  function easeInOutCubic(p) {
    p = clamp01(p);
    return p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2;
  }

  /**
   * Closed-form damped harmonic oscillator step response (0 -> 1).
   * Default stiffness=260, damping=26 gives crisp Apple/Dribbble feel with ~2-3% subtle overshoot.
   */
  function spring(elapsedSec, opts) {
    if (elapsedSec <= 0) return 0;
    var k = (opts && opts.stiffness) || 260;
    var c = (opts && opts.damping) || 26;
    var m = (opts && opts.mass) || 1;
    var w0 = Math.sqrt(k / m);
    var zeta = c / (2 * Math.sqrt(k * m));
    var t = elapsedSec;

    if (zeta < 1) {
      var wd = w0 * Math.sqrt(1 - zeta * zeta);
      var env = Math.exp(-zeta * w0 * t);
      return 1 - env * (Math.cos(wd * t) + (zeta * w0 / wd) * Math.sin(wd * t));
    }
    if (Math.abs(zeta - 1) < 1e-4) {
      var envC = Math.exp(-w0 * t);
      return 1 - envC * (1 + w0 * t);
    }
    var r1 = -w0 * (zeta - Math.sqrt(zeta * zeta - 1));
    var r2 = -w0 * (zeta + Math.sqrt(zeta * zeta - 1));
    var c1 = r2 / (r2 - r1);
    var c2 = -r1 / (r2 - r1);
    return 1 - (c1 * Math.exp(r1 * t) + c2 * Math.exp(r2 * t));
  }

  /**
   * Continuous multi-state morphing: sums one closed-form spring per target change.
   * Example: Motion.multiSpring(t, [{ t: 0, v: 220 }, { t: 2.0, v: 640 }, { t: 5.5, v: 920 }])
   */
  function multiSpring(tSec, keyframes, opts) {
    if (!keyframes || keyframes.length === 0) return 0;
    var val = keyframes[0].v;
    for (var i = 1; i < keyframes.length; i++) {
      var dt = tSec - keyframes[i].t;
      if (dt > 0) {
        var delta = keyframes[i].v - keyframes[i - 1].v;
        val += delta * spring(dt, keyframes[i].spring || opts);
      }
    }
    return val;
  }

  /**
   * Dual-spring liquid motion: leading edge moves faster than trailing edge so bars/pills stretch naturally.
   */
  function dualSpring(tSec, tStart, from, to, fastOpts, slowOpts) {
    var dt = tSec - tStart;
    var pFast = spring(dt, fastOpts || { stiffness: 360, damping: 28 });
    var pSlow = spring(dt, slowOpts || { stiffness: 180, damping: 24 });
    return {
      lead: lerp(from, to, pFast),
      trail: lerp(from, to, pSlow),
    };
  }

  function remap(t, t0, t1, y0, y1, easeFn) {
    if (t1 === t0) return t >= t1 ? y1 : y0;
    var p = clamp01((t - t0) / (t1 - t0));
    if (typeof easeFn === 'function') p = easeFn(p);
    return lerp(y0, y1, p);
  }

  /** Approximate instantaneous velocity of spring() (units/sec) for driving velocity-coupled motion blur. */
  function springVelocity(elapsedSec, opts) {
    if (elapsedSec <= 0) return 0;
    var eps = 0.002;
    return (spring(elapsedSec + eps, opts) - spring(Math.max(0, elapsedSec - eps), opts)) / (2 * eps);
  }

  /** Asymmetric organic stagger (in seconds) so items never feel like robotic lockstep slides. */
  function staggerAsym(index, baseSec) {
    var b = baseSec || 0.09;
    var acc = 0;
    for (var i = 0; i < index; i++) {
      acc += b * (1 - 0.14 * Math.min(i, 4));
    }
    return acc;
  }

  global.Motion = {
    clamp01: clamp01,
    lerp: lerp,
    smoothstep: smoothstep,
    easeOutExpo: easeOutExpo,
    easeOutQuint: easeOutQuint,
    easeInOutCubic: easeInOutCubic,
    spring: spring,
    springVelocity: springVelocity,
    multiSpring: multiSpring,
    dualSpring: dualSpring,
    remap: remap,
    staggerAsym: staggerAsym,
  };
})(window);
