// L'anneau de clic, dessiné par OpenScreen sur la vidéo montée : ses clics sont déjà placés
// à travers les zooms (ctx.clicks, en uv de sortie). Net pendant 0,4 s, pour l'image du guide,
// puis il s'élargit et s'efface.
fn effect(uv: vec2<f32>) -> vec4<f32> {
    var c = frame(uv);
    let teinte = vec3<f32>(0.976, 0.451, 0.086);
    for (var i = 0; i < 4; i++) {
        let k = ctx.clicks[i];
        if (k.w < 0.5 || k.z > 1.0) {
            continue;
        }
        let d = uv - k.xy;
        let ecart = length(vec2<f32>(d.x * ctx.aspect, d.y));
        let ouverture = smoothstep(0.4, 1.0, k.z);
        let rayon = fx_px(26.0) + fx_px(30.0) * ouverture;
        let bord = 1.0 - smoothstep(fx_px(2.0), fx_px(4.5), abs(ecart - rayon));
        c = vec4<f32>(mix(c.rgb, teinte, bord * (1.0 - ouverture) * 0.95), c.a);
    }
    return c;
}
