import { useEffect, useRef } from 'react';

const VERT = `
precision highp float;

// aParam: x = radius / u [0..1], y = angle [0..2PI], z = random seed [0..1], w = layer (0=core, 1=spiral arms, 2=deep starfield)
attribute vec4 aParam;
// aExtra: x = scatterX [-1..1], y = scatterY [-1..1], z = star magnitude seed [0..1], w = arm index / depth
attribute vec4 aExtra;

uniform float uTime;
uniform float uScroll;      // smoothed scroll progress [0..1.5]
uniform vec2 uMouse;        // [-1..1]
uniform float uMouseActive;
uniform vec2 uRipplePos;    // [-1..1]
uniform float uRippleAge;
uniform float uEnergy;      // typing/focus pulse [0..1]
uniform vec2 uResolution;
uniform float uDpr;
uniform float uDark;

varying float vLayer;
varying float vWarmth;
varying float vAlpha;
varying float vStarClass;   // > 0.85 triggers subtle 4-point astronomical star glint

void main() {
    float rNorm = aParam.x;
    float baseAngle = aParam.y;
    float rnd = aParam.z;
    float layer = aParam.w;

    float scatX = aExtra.x;
    float scatY = aExtra.y;
    float magSeed = aExtra.z;
    float armIdx = aExtra.w;

    float t = uTime;
    float scroll = uScroll;

    vec3 world;
    float warmth = 0.0;
    float alpha = 1.0;

    // Fine astronomical star magnitudes: 92% crisp micro-pinpoints, rare delicate hero stars
    float starClass = pow(magSeed, 3.2);
    float twinkle = 0.72 + 0.28 * sin(t * (0.9 + rnd * 2.2) + baseAngle * 7.0 + magSeed * 31.0);
    float sizePx;

    float aspect = uResolution.x / max(uResolution.y, 1.0);
    float fov = 1.65;

    if (layer < 1.5) {
        // Wide, airy 3D Spiral Galaxy sweeping edge-to-edge across the Hero
        float isCore = 1.0 - step(0.5, layer);

        // Spread gently across the entire Hero (no heavy clump behind the title)
        float r = isCore > 0.5
            ? 0.25 + pow(rNorm, 0.95) * 2.65
            : 0.65 + pow(rNorm, 0.72) * 7.40;

        // Differential Keplerian rotation: inner stars orbit gently faster, zero loop seam
        float orbitSpeed = (0.038 / (0.45 + r * 0.42));
        float spiralAngle = isCore > 0.5
            ? baseAngle + t * orbitSpeed * 1.25 + scroll * 0.40
            : armIdx * 2.094395 + r * (0.86 - scroll * 0.12) + t * orbitSpeed + scroll * 0.28;

        // Airy ribbon spread so stars breathe across the full space
        float spread = isCore > 0.5
            ? (0.35 + r * 0.42)
            : (0.42 + r * 0.34) * (1.0 + scroll * 0.22);

        float cosA = cos(spiralAngle);
        float sinA = sin(spiralAngle);

        float gx = cosA * r + scatX * spread;
        float gy = sinA * r + scatY * spread;
        float thickness = isCore > 0.5
            ? (0.50 * exp(-r * 0.45))
            : (0.34 * exp(-r * 0.16) + 0.14);
        float gz = (rnd - 0.5) * 2.0 * thickness;

        float tiltX = 0.62 - scroll * 0.18;
        float tiltZ = -0.22 + scroll * 0.10;

        float cx = cos(tiltX), sx = sin(tiltX);
        vec3 p = vec3(gx, gy * cx - gz * sx, gy * sx + gz * cx);

        float cz = cos(tiltZ), sz = sin(tiltZ);
        p = vec3(p.x * cz - p.y * sz, p.x * sz + p.y * cz, p.z);

        p.y += scroll * 1.15;
        p.z -= 0.35 - scroll * 0.45;

        float expand = smoothstep(0.15, 1.3, scroll) * (0.12 + rnd * 0.30);
        p += normalize(p + vec3(0.0001)) * expand;

        world = p;

        float coreProximity = exp(-r * 0.42);
        float armKnot = step(0.82, rnd) * 0.65;
        warmth = clamp(coreProximity * 1.05 + (isCore * 0.32) + armKnot + uEnergy * 0.28, 0.0, 1.2);

        float edgeFade = smoothstep(8.4, 2.0, r);
        alpha = (0.58 + starClass * 0.42) * twinkle * (0.58 + 0.42 * edgeFade);
        sizePx = (1.25 + starClass * 2.15 + uEnergy * 0.35) * uDpr;
    } else {
        // Layer 2: Full-viewport multi-plane starfield (even edge-to-edge & top-to-bottom coverage)
        float depth = armIdx; // [0..1] 0 = far plane, 1 = near plane
        float z = -3.8 + depth * 4.6;
        float planeDist = 5.4 - z;
        float halfH = (planeDist / fov) * 1.16;
        float halfW = halfH * aspect * 1.12;

        float yNorm = fract(baseAngle / 6.28318 + scroll * (0.16 + depth * 0.46) + t * 0.0035 * (0.4 + depth));
        float xNorm = fract(rNorm + t * 0.0018 * (0.3 + depth) * (rnd > 0.5 ? 1.0 : -1.0));

        float x = (xNorm * 2.0 - 1.0) * halfW;
        float y = (yNorm * 2.0 - 1.0) * halfH;
        world = vec3(x, y, z);

        warmth = step(0.76, rnd) * (0.72 + 0.28 * magSeed);
        alpha = (0.54 + starClass * 0.46) * twinkle * (0.58 + 0.42 * depth);
        sizePx = (1.15 + starClass * 1.95) * uDpr;
    }

    // Smooth 3D orbital camera parallax from cursor + scroll
    float camYaw = uMouse.x * 0.11 * uMouseActive + scroll * 0.18;
    float camPitch = -uMouse.y * 0.075 * uMouseActive - scroll * 0.12;

    float cy = cos(camYaw), sy = sin(camYaw);
    world.xz = mat2(cy, -sy, sy, cy) * world.xz;
    float cp = cos(camPitch), sp = sin(camPitch);
    world.yz = mat2(cp, -sp, sp, cp) * world.yz;

    // Interactive cursor gravitational swirl & starlight brightening
    vec2 mouseWorld = vec2(uMouse.x * 3.6, uMouse.y * 2.1);
    vec2 dM = world.xy - mouseWorld;
    float distM = length(dM);
    float mInf = exp(-distM * distM * 0.78) * uMouseActive;
    vec2 dirM = distM > 0.001 ? normalize(dM) : vec2(0.0);
    vec2 tangM = vec2(-dirM.y, dirM.x);
    world.xy += (dirM * 0.18 + tangM * 0.14) * mInf;
    world.z += mInf * 0.22;

    // Click cosmic shockwave ripple
    vec2 ripWorld = vec2(uRipplePos.x * 3.6, uRipplePos.y * 2.1);
    vec2 dR = world.xy - ripWorld;
    float distR = length(dR);
    float ripRad = uRippleAge * 4.4;
    float rInf = exp(-pow((distR - ripRad) * 2.1, 2.0)) * exp(-uRippleAge * 1.05);
    vec2 dirR = distR > 0.001 ? normalize(dR) : vec2(0.0);
    world.xy += dirR * rInf * 0.28;
    world.z += rInf * 0.32;

    // Boost starlight & size slightly on cursor/ripple
    warmth += mInf * 0.35 + rInf * 0.55;
    starClass = clamp(starClass + mInf * 0.35 + rInf * 0.5, 0.0, 1.0);
    sizePx += (mInf * 1.1 + rInf * 1.5) * uDpr;

    // Perspective projection
    vec3 camPos = vec3(0.0, 0.05, 5.4);
    vec3 rel = world - camPos;
    float dist = max(-rel.z, 0.45);
    vec2 proj = vec2(rel.x * fov / aspect, rel.y * fov) / dist;

    float depthFade = smoothstep(14.0, 1.6, dist);
    vLayer = layer;
    vWarmth = warmth;
    vStarClass = starClass;
    vAlpha = clamp(alpha * depthFade, 0.0, 1.0);

    gl_Position = vec4(proj, clamp((dist - 0.3) / 14.0, 0.0, 1.0) * 2.0 - 1.0, 1.0);
    gl_PointSize = clamp(sizePx * (4.6 / dist), 1.15, 4.6 * uDpr);
}
`;

const FRAG = `
precision highp float;

uniform float uDark;

varying float vLayer;
varying float vWarmth;
varying float vAlpha;
varying float vStarClass;

void main() {
    vec2 uv = gl_PointCoord - 0.5;
    float d = length(uv);
    if (d > 0.5) discard;

    // Fine, razor-crisp star point (never chunky) with subtle optical glow
    float disc = smoothstep(0.38, 0.10, d);
    float halo = exp(-d * d * 18.0) * 0.26;

    // Delicate 4-point astronomical glint only on the rarest hero stars
    float glintMask = smoothstep(0.72, 0.98, vStarClass);
    float spikeH = exp(-abs(uv.y) * 24.0 - abs(uv.x) * 5.0);
    float spikeV = exp(-abs(uv.x) * 24.0 - abs(uv.y) * 5.0);
    float glint = (spikeH + spikeV) * 0.32 * glintMask;

    float shape = clamp(disc * 0.92 + halo + glint, 0.0, 1.15);

    vec3 colFlame  = vec3(0.980, 0.365, 0.098); // #FA5D19
    vec3 colGold   = vec3(1.00, 0.78, 0.42);
    vec3 colWarmWh = vec3(1.00, 0.96, 0.90);

    vec3 col;
    float outAlpha = shape * vAlpha;

    if (uDark > 0.5) {
        // Dark Mode: luminous deep-space starfield — ice-blue/white outer stars, amber-gold galactic core
        vec3 coolStar = mix(vec3(0.64, 0.78, 1.00), vec3(0.96, 0.97, 1.00), smoothstep(0.12, 0.82, vStarClass));
        vec3 warmStar = mix(colFlame, colGold, smoothstep(0.32, 0.92, vStarClass));
        col = mix(coolStar, warmStar, smoothstep(0.28, 0.90, vWarmth));
        col = mix(col, colWarmWh, disc * smoothstep(0.40, 0.95, vStarClass) * 0.65);
    } else {
        // Light Mode (#F8F7F4 warm stone paper): crisp high-contrast obsidian-slate & Flame-Orange star points
        vec3 inkStar   = vec3(0.06, 0.07, 0.10);   // crisp obsidian star point
        vec3 slateStar = vec3(0.16, 0.24, 0.38);   // rich celestial slate-blue star
        vec3 deepAmber = vec3(0.86, 0.28, 0.04);   // punchy burnt Flame Orange
        vec3 coolStar  = mix(slateStar, inkStar, smoothstep(0.15, 0.80, vStarClass));
        vec3 warmStar  = mix(deepAmber, colFlame, smoothstep(0.18, 0.85, vStarClass));
        col = mix(coolStar, warmStar, smoothstep(0.28, 0.86, vWarmth));
        outAlpha *= 0.92;
    }

    gl_FragColor = vec4(col, clamp(outAlpha, 0.0, 0.96));
}
`;

function compileShader(gl, type, src) {
    const sh = gl.createShader(type);
    if (!sh) return null;
    gl.shaderSource(sh, src);
    gl.compileShader(sh);
    if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) {
        gl.deleteShader(sh);
        return null;
    }
    return sh;
}

function createProgram(gl, vsSrc, fsSrc) {
    const vs = compileShader(gl, gl.VERTEX_SHADER, vsSrc);
    const fs = compileShader(gl, gl.FRAGMENT_SHADER, fsSrc);
    if (!vs || !fs) return null;
    const prog = gl.createProgram();
    if (!prog) return null;
    gl.attachShader(prog, vs);
    gl.attachShader(prog, fs);
    gl.linkProgram(prog);
    gl.deleteShader(vs);
    gl.deleteShader(fs);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) {
        gl.deleteProgram(prog);
        return null;
    }
    return prog;
}

function buildGalaxyStars(coreCount, armCount, deepCount) {
    const total = coreCount + armCount + deepCount;
    const param = new Float32Array(total * 4);
    const extra = new Float32Array(total * 4);

    let s = 84217;
    const rand = () => {
        s = (s * 16807) % 2147483647;
        return (s - 1) / 2147483646;
    };
    // Approximate Gaussian scatter in [-1..1] for natural galactic arm density
    const gauss = () => ((rand() + rand() + rand()) / 3.0 - 0.5) * 2.4;

    let off = 0;

    // Layer 0: Galactic core & warm amber bulge
    for (let i = 0; i < coreCount; i++) {
        param[off] = rand();
        param[off + 1] = rand() * Math.PI * 2;
        param[off + 2] = rand();
        param[off + 3] = 0.0;

        extra[off] = gauss();
        extra[off + 1] = gauss();
        extra[off + 2] = rand();
        extra[off + 3] = 0.0;
        off += 4;
    }

    // Layer 1: 3 sweeping logarithmic spiral arms
    for (let i = 0; i < armCount; i++) {
        param[off] = rand();
        param[off + 1] = rand() * Math.PI * 2;
        param[off + 2] = rand();
        param[off + 3] = 1.0;

        extra[off] = gauss();
        extra[off + 1] = gauss();
        extra[off + 2] = rand();
        extra[off + 3] = i % 3;
        off += 4;
    }

    // Layer 2: Deep-field multi-plane background stars
    for (let i = 0; i < deepCount; i++) {
        param[off] = rand();
        param[off + 1] = rand() * Math.PI * 2;
        param[off + 2] = rand();
        param[off + 3] = 2.0;

        extra[off] = 0.0;
        extra[off + 1] = 0.0;
        extra[off + 2] = rand();
        extra[off + 3] = rand(); // depth plane [0..1]
        off += 4;
    }

    return { param, extra, total };
}

/**
 * Pure procedural 3D WebGL galaxy starfield (22,000 pinpoint stars, zero video files, zero loop seams):
 * - Tilted 3-arm logarithmic spiral galaxy + warm amber galactic bulge + deep-field parallax starfield
 * - Pinpoint star cores with power-law magnitude distribution, twinkling, and subtle 4-point diffraction glints
 * - Evolves smoothly with vertical scroll parallax (multi-plane depth drift, orbital tilt & unfurling)
 * - Reacts in real time to cursor gravitational swirl, click cosmic shockwaves, and chat typing energy
 * - Adapts natively to both Light Mode (#F8F7F4) and Dark Mode (#0A0A0B)
 */
/** `dark` draws the night sky whatever the theme: for a band that is always dark. */
export function AscendParticlesCanvas({ typingPulse = 0, focused = false, dark = false }) {
    const canvasRef = useRef(null);
    const stateRef = useRef({
        tx: 0,
        ty: 0,
        mx: 0,
        my: 0,
        active: 0,
        tActive: 0,
        rx: 0,
        ry: 0,
        rAge: 99,
        energy: 0,
        tEnergy: 0,
        focused: false,
        scroll: 0,
        tScroll: 0,
        visible: true,
    });

    useEffect(() => {
        if (typingPulse > 0) {
            stateRef.current.tEnergy = Math.min(1.0, stateRef.current.tEnergy + 0.45);
        }
    }, [typingPulse]);

    useEffect(() => {
        stateRef.current.focused = focused;
        stateRef.current.tEnergy = focused ? Math.max(stateRef.current.tEnergy, 0.35) : 0;
    }, [focused]);

    useEffect(() => {
        const canvas = canvasRef.current;
        if (!canvas) return undefined;

        const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
        const container = canvas.parentElement;

        const readScroll = () => {
            const h = Math.max(container?.offsetHeight || window.innerHeight, 1);
            const s = Math.max(0, Math.min(1.5, window.scrollY / h));
            stateRef.current.tScroll = s;
        };
        readScroll();

        const onMove = (e) => {
            if (!container) return;
            const r = container.getBoundingClientRect();
            stateRef.current.tx = Math.max(-1, Math.min(1, ((e.clientX - r.left) / Math.max(r.width, 1)) * 2 - 1));
            stateRef.current.ty = Math.max(-1, Math.min(1, -(((e.clientY - r.top) / Math.max(r.height, 1)) * 2 - 1)));
            stateRef.current.tActive = 1;
        };
        const onLeave = () => {
            stateRef.current.tActive = 0;
        };
        const onDown = (e) => {
            if (!container) return;
            const r = container.getBoundingClientRect();
            stateRef.current.rx = Math.max(-1, Math.min(1, ((e.clientX - r.left) / Math.max(r.width, 1)) * 2 - 1));
            stateRef.current.ry = Math.max(-1, Math.min(1, -(((e.clientY - r.top) / Math.max(r.height, 1)) * 2 - 1)));
            stateRef.current.rAge = 0;
        };

        window.addEventListener('scroll', readScroll, { passive: true });
        container?.addEventListener('pointermove', onMove, { passive: true });
        container?.addEventListener('pointerleave', onLeave, { passive: true });
        container?.addEventListener('pointerdown', onDown, { passive: true });

        const gl = canvas.getContext('webgl', {
            alpha: false,
            antialias: true,
            depth: false,
            powerPreference: 'high-performance',
        });

        if (!gl) {
            return () => {
                window.removeEventListener('scroll', readScroll);
                container?.removeEventListener('pointermove', onMove);
                container?.removeEventListener('pointerleave', onLeave);
                container?.removeEventListener('pointerdown', onDown);
            };
        }

        const prog = createProgram(gl, VERT, FRAG);
        if (!prog) return undefined;

        // 30,000 fine 3D stars: 2,000 subtle core + 10,000 wide spiral arms + 18,000 evenly spread full-viewport parallax stars
        const geo = buildGalaxyStars(2000, 10000, 18000);
        const vboParam = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, vboParam);
        gl.bufferData(gl.ARRAY_BUFFER, geo.param, gl.STATIC_DRAW);

        const vboExtra = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, vboExtra);
        gl.bufferData(gl.ARRAY_BUFFER, geo.extra, gl.STATIC_DRAW);

        const loc = {
            aParam: gl.getAttribLocation(prog, 'aParam'),
            aExtra: gl.getAttribLocation(prog, 'aExtra'),
            uTime: gl.getUniformLocation(prog, 'uTime'),
            uScroll: gl.getUniformLocation(prog, 'uScroll'),
            uMouse: gl.getUniformLocation(prog, 'uMouse'),
            uMouseActive: gl.getUniformLocation(prog, 'uMouseActive'),
            uRipplePos: gl.getUniformLocation(prog, 'uRipplePos'),
            uRippleAge: gl.getUniformLocation(prog, 'uRippleAge'),
            uEnergy: gl.getUniformLocation(prog, 'uEnergy'),
            uResolution: gl.getUniformLocation(prog, 'uResolution'),
            uDpr: gl.getUniformLocation(prog, 'uDpr'),
            uDark: gl.getUniformLocation(prog, 'uDark'),
        };

        let raf = 0;
        let last = performance.now();
        let elapsed = 2.0;
        let dpr = Math.min(window.devicePixelRatio || 1, 2);

        const resize = () => {
            dpr = Math.min(window.devicePixelRatio || 1, 2);
            const w = Math.max(1, Math.round((canvas.clientWidth || window.innerWidth) * dpr));
            const h = Math.max(1, Math.round((canvas.clientHeight || window.innerHeight) * dpr));
            if (canvas.width !== w || canvas.height !== h) {
                canvas.width = w;
                canvas.height = h;
                gl.viewport(0, 0, w, h);
            }
        };
        resize();
        const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(resize) : null;
        ro?.observe(canvas);

        const render = (now) => {
            const dt = Math.min(0.05, Math.max(0.001, (now - last) * 0.001));
            last = now;
            if (!reducedMotion) elapsed += dt;

            const st = stateRef.current;
            const lerp = 1 - Math.exp(-dt * 6.0);
            st.mx += (st.tx - st.mx) * lerp;
            st.my += (st.ty - st.my) * lerp;
            st.active += (st.tActive - st.active) * (1 - Math.exp(-dt * 4.0));
            st.scroll += (st.tScroll - st.scroll) * (1 - Math.exp(-dt * 7.5));
            st.rAge = Math.min(99, st.rAge + dt);
            st.tEnergy = Math.max(st.focused ? 0.32 : 0, st.tEnergy - dt * 0.55);
            st.energy += (st.tEnergy - st.energy) * (1 - Math.exp(-dt * 6.0));

            const isDark = dark || document.documentElement.dataset.mode === 'dark';

            // The night sky takes the ground of the dark theme, read again only when the theme changes.
            const mode = document.documentElement.dataset.mode;
            if (mode !== st.mode) {
                st.mode = mode;
                const hex = /^#([0-9a-f]{6})$/i.exec(getComputedStyle(document.documentElement).getPropertyValue('--ground').trim());
                st.ground = hex ? [0, 2, 4].map((i) => parseInt(hex[1].slice(i, i + 2), 16) / 255) : null;
            }
            if (isDark && !dark && st.ground) {
                gl.clearColor(st.ground[0], st.ground[1], st.ground[2], 1.0);
            } else if (isDark) {
                gl.clearColor(0.0392, 0.0392, 0.0431, 1.0); // #0A0A0B
            } else {
                gl.clearColor(0.9725, 0.9686, 0.9569, 1.0); // #F8F7F4
            }
            gl.clear(gl.COLOR_BUFFER_BIT);
            gl.enable(gl.BLEND);
            if (isDark) {
                gl.blendFunc(gl.SRC_ALPHA, gl.ONE);
            } else {
                gl.blendFunc(gl.SRC_ALPHA, gl.ONE_MINUS_SRC_ALPHA);
            }

            gl.useProgram(prog);

            gl.bindBuffer(gl.ARRAY_BUFFER, vboParam);
            gl.enableVertexAttribArray(loc.aParam);
            gl.vertexAttribPointer(loc.aParam, 4, gl.FLOAT, false, 0, 0);

            gl.bindBuffer(gl.ARRAY_BUFFER, vboExtra);
            gl.enableVertexAttribArray(loc.aExtra);
            gl.vertexAttribPointer(loc.aExtra, 4, gl.FLOAT, false, 0, 0);

            gl.uniform1f(loc.uTime, elapsed);
            gl.uniform1f(loc.uScroll, st.scroll);
            gl.uniform2f(loc.uMouse, st.mx, st.my);
            gl.uniform1f(loc.uMouseActive, st.active);
            gl.uniform2f(loc.uRipplePos, st.rx, st.ry);
            gl.uniform1f(loc.uRippleAge, st.rAge);
            gl.uniform1f(loc.uEnergy, st.energy);
            gl.uniform2f(loc.uResolution, canvas.width, canvas.height);
            gl.uniform1f(loc.uDpr, dpr);
            gl.uniform1f(loc.uDark, isDark ? 1.0 : 0.0);

            gl.drawArrays(gl.POINTS, 0, geo.total);

            if (!reducedMotion && st.visible) {
                raf = window.requestAnimationFrame(render);
            }
        };

        const io = typeof IntersectionObserver !== 'undefined'
            ? new IntersectionObserver(
                ([entry]) => {
                    const was = stateRef.current.visible;
                    stateRef.current.visible = entry.isIntersecting;
                    if (entry.isIntersecting && !was && !reducedMotion) {
                        last = performance.now();
                        raf = window.requestAnimationFrame(render);
                    }
                },
                { threshold: 0.01 },
            )
            : null;
        io?.observe(canvas);

        raf = window.requestAnimationFrame(render);

        return () => {
            window.cancelAnimationFrame(raf);
            ro?.disconnect();
            io?.disconnect();
            window.removeEventListener('scroll', readScroll);
            container?.removeEventListener('pointermove', onMove);
            container?.removeEventListener('pointerleave', onLeave);
            container?.removeEventListener('pointerdown', onDown);
            gl.deleteBuffer(vboParam);
            gl.deleteBuffer(vboExtra);
            gl.deleteProgram(prog);
        };
    }, []);

    return (
        <canvas
            ref={canvasRef}
            aria-hidden="true"
            className="pointer-events-none absolute inset-0 h-full w-full"
        />
    );
}
