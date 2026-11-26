//! Le préparateur de vidéos d'Agent-Formation (lot 4, brief § chaîne média). Il prend une vidéo envoyée par un poste,
//! en fait du HLS chiffré en AES-128 (1080p, 720p, 360p, jamais plus grand que la source), l'image d'aperçu et une
//! miniature par chapitre, puis rend la clé à la plateforme, qui la garde chiffrée. Il ne parle qu'à la plateforme, par
//! son jeton ; le stockage, il ne le voit que par des liens signés.
mod epissure;
mod hls;
mod hyperframes;
mod montage;
mod rendu;
mod sous_titres;

use std::fs::{self, File};
use std::io::{self, Read, Write};
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::thread::sleep;
use std::time::Duration;

use base64::Engine;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use ureq::Agent;

const ATTENTE: Duration = Duration::from_secs(5);
/// Les noms par appel de liens : bien moins que ce que la plateforme accepte.
const PAQUET_LIENS: usize = 500;

struct Plateforme {
    adresse: String,
    jeton: String,
    http: Agent,
}

impl Plateforme {
    fn appel(&self, chemin: &str, corps: Value) -> Result<(u16, Value), String> {
        let url = format!("{}/api/media-worker{chemin}", self.adresse);
        let mut reponse = self
            .http
            .post(&url)
            .header("authorization", &format!("Bearer {}", self.jeton))
            .content_type("application/json")
            .send(corps.to_string())
            .map_err(|e| format!("plateforme injoignable : {e}"))?;
        let statut = reponse.status().as_u16();
        let texte = reponse.body_mut().read_to_string().unwrap_or_default();
        Ok((statut, serde_json::from_str(&texte).unwrap_or(Value::Null)))
    }
}

fn main() -> ExitCode {
    let variable = |nom: &str| std::env::var(nom).unwrap_or_default().trim().to_string();
    let (adresse, jeton) = (variable("PLATFORM_URL"), variable("MEDIA_WORKER_TOKEN"));
    if adresse.is_empty() || jeton.len() < 32 {
        eprintln!("PLATFORM_URL et MEDIA_WORKER_TOKEN (.env.media) sont nécessaires.");
        return ExitCode::from(2);
    }
    let http: Agent = Agent::config_builder()
        .http_status_as_error(false)
        .timeout_global(Some(Duration::from_secs(3600)))
        .build()
        .into();
    let plateforme = Plateforme {
        adresse: adresse.trim_end_matches('/').into(),
        jeton,
        http,
    };
    let travail = PathBuf::from(std::env::var("MEDIA_WORK_DIR").unwrap_or_else(|_| "/work".into()));
    println!(
        "Préparateur de vidéos à l'écoute de {}.",
        plateforme.adresse
    );
    loop {
        match plateforme.appel("/jobs/next", json!({})) {
            Ok((200, tache)) => traiter(&plateforme, &travail, &tache),
            Ok((204, _)) => sleep(ATTENTE),
            Ok((statut, _)) => {
                eprintln!("la plateforme a répondu {statut} : jeton refusé ?");
                sleep(ATTENTE * 6);
            }
            Err(e) => {
                eprintln!("{e}");
                sleep(ATTENTE);
            }
        }
    }
}

/// Une vidéo, du téléchargement au résultat. Le dossier de travail est effacé ensuite, clé comprise.
fn traiter(plateforme: &Plateforme, travail: &Path, tache: &Value) {
    let id = tache["id"].as_str().unwrap_or_default().to_string();
    let dossier = travail.join(&id);
    println!("vidéo {id}, essai {}", tache["attempt"]);
    let resultat = match tache["kind"].as_str() {
        Some("render") => rendre(plateforme, &dossier, tache),
        Some("preview") => apercevoir(plateforme, &dossier, tache),
        Some("preview_2d") => apercevoir_2d(plateforme, &dossier, tache),
        Some("render_2d") => rendre_2d(plateforme, &dossier, tache),
        Some("splice_chapters") => episser(plateforme, &dossier, tache),
        _ => preparer(plateforme, &dossier, tache),
    };
    let _ = fs::remove_dir_all(&dossier);
    match resultat {
        Ok(()) => println!("vidéo {id} prête"),
        Err(raison) => {
            eprintln!("vidéo {id} : {raison}");
            if let Err(e) = plateforme.appel(&format!("/jobs/{id}/fail"), json!({"reason": raison}))
            {
                eprintln!("{e}");
            }
        }
    }
}

fn preparer(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    fs::create_dir_all(dossier.join("hls")).map_err(|e| e.to_string())?;
    let source = dossier.join("source.mp4");
    telecharger(
        &plateforme.http,
        tache["source_url"].as_str().unwrap_or_default(),
        &source,
        tache,
    )?;

    let filmes: Vec<montage::Chapitre> = tache["chapters"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|c| {
            Some(montage::Chapitre {
                etape: c["step"].as_u64()?,
                debut: c["start_ms"].as_u64()?,
                fin: c["end_ms"].as_u64()?,
                clic: c["click_ms"].as_u64(),
                pause: c["pause_ms"].as_u64().unwrap_or(0).min(10_000),
            })
        })
        .collect();
    // Un montage (lot 5) : la vidéo filmée et sa voix off deviennent une vidéo de plus, préparée comme la première.
    let (video, chapitres, montage) = if tache["kind"] == "montage" {
        let (video, plan, placements) = monter(plateforme, dossier, &source, &filmes, tache)?;
        (video, plan.chapitres.clone(), Some((plan, placements)))
    } else {
        (source.clone(), filmes, None)
    };
    // L'image du guide : l'instant du clic, ou la fin de l'étape (une saisie faite) quand elle n'a pas de clic.
    let debuts: Vec<(u64, u64, u64)> = chapitres
        .iter()
        .map(|c| {
            (
                c.etape,
                c.debut,
                c.clic.unwrap_or(c.fin.saturating_sub(150).max(c.debut)),
            )
        })
        .collect();
    let prefixe = tache["prefix"].as_str().unwrap_or_default();
    let fait = hls::preparer(&video, &dossier.join("hls"), &debuts, prefixe)?;

    // Les fichiers à écrire dans le stockage : tout ce que ffmpeg a fait, jamais la clé.
    let noms = fait.fichiers.clone();
    let mut liens = serde_json::Map::new();
    for paquet in noms.chunks(PAQUET_LIENS) {
        match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": paquet}))? {
            (200, corps) => liens.extend(corps["urls"].as_object().cloned().unwrap_or_default()),
            (statut, corps) => {
                return Err(format!("liens refusés ({statut}) : {}", corps["message"]));
            }
        }
    }
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join("hls").join(nom))?;
    }

    let rendus: Vec<Value> = fait
        .rendus
        .iter()
        .map(|r| json!({"playlist": r.playlist, "height": r.hauteur, "width": r.largeur, "bandwidth": r.debit}))
        .collect();
    let mut corps = json!({
        "duration_ms": fait.duree_ms,
        "renditions": rendus,
        "poster": fait.apercu,
        "thumbnails": fait.miniatures.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "guide": fait.guide.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "key": base64::engine::general_purpose::STANDARD.encode(fait.cle),
    });
    if let Some((plan, placements)) = montage {
        corps["chapters"] = json!(plan
            .chapitres
            .iter()
            .map(|c| {
                let mut ch = json!({"step": c.etape, "start_ms": c.debut, "end_ms": c.fin.min(fait.duree_ms)});
                if let Some(k) = c.clic {
                    ch["click_ms"] = json!(k.min(fait.duree_ms));
                }
                ch
            })
            .collect::<Vec<_>>());
        corps["placements"] = json!(placements);
    }
    match plateforme.appel(&format!("/jobs/{id}/complete"), corps)? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// Le guide mis en scène (retours d'essai du 10/11) : les pages que la plateforme a signées, rendues par Chromium, et
/// une animation par étape, posée par ffmpeg sur le fond que Chromium a rendu. Tout part dans le stockage, ou rien.
fn rendre(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    fs::create_dir_all(dossier).map_err(|e| e.to_string())?;
    let chromium = std::env::var("CHROMIUM").unwrap_or_else(|_| "chromium".into());
    let mut hotes: Vec<&str> = tache["hosts"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(Value::as_str)
        .collect();
    // La plateforme sous un nom à Chromium : `app` est une extension que Chrome force en HTTPS (liste HSTS).
    let (base, alias) = alias_plateforme(&plateforme.adresse);
    if let Some(regle) = &alias {
        hotes.push(regle);
    }
    let nom_sur = |n: &str| {
        !n.is_empty()
            && n.len() <= 64
            && n.bytes()
                .all(|o| o.is_ascii_lowercase() || o.is_ascii_digit() || b"_.-".contains(&o))
    };
    let mut noms = Vec::new();
    for page in tache["pages"].as_array().into_iter().flatten() {
        let nom = page["name"]
            .as_str()
            .filter(|n| nom_sur(n))
            .ok_or("page sans nom sûr")?;
        let sortie = match page["format"].as_str() {
            Some("png") => rendu::Sortie::Png {
                largeur: page["width"].as_u64().unwrap_or(1600).min(4000) as u32,
                hauteur: page["height"].as_u64().unwrap_or(1000).min(4000) as u32,
            },
            _ => rendu::Sortie::Pdf,
        };
        // La plateforme donne un chemin signé ; le préparateur y met sa propre adresse, la seule qu'il connaisse.
        let url = format!(
            "{base}{}",
            page["path"]
                .as_str()
                .filter(|p| p.starts_with("/render/"))
                .ok_or("page sans chemin signé")?
        );
        rendu::page(&chromium, &url, &sortie, &dossier.join(nom), &hotes)?;
        noms.push(nom.to_string());
    }
    let clips: Vec<&Value> = tache["clips"].as_array().into_iter().flatten().collect();
    if !clips.is_empty() {
        let source = dossier.join("source.mp4");
        telecharger(
            &plateforme.http,
            tache["source_url"].as_str().unwrap_or_default(),
            &source,
            tache,
        )?;
        for clip in clips {
            let nom = clip["name"]
                .as_str()
                .filter(|n| nom_sur(n))
                .ok_or("animation sans nom sûr")?;
            let page = |cle: &str| {
                clip[cle]
                    .as_str()
                    .filter(|n| noms.iter().any(|x| x == n))
                    .map(|n| dossier.join(n))
            };
            let (Some(fond), Some(masque)) = (page("background"), page("mask")) else {
                return Err(format!("{nom} : fond ou masque absent"));
            };
            let c = &clip["frame"];
            let cadre = rendu::Cadre {
                x: c["x"].as_u64().unwrap_or(0) as u32,
                y: c["y"].as_u64().unwrap_or(0) as u32,
                largeur: c["width"].as_u64().unwrap_or(1200).max(2) as u32 & !1,
                hauteur: c["height"].as_u64().unwrap_or(750).max(2) as u32 & !1,
            };
            let plage = (
                clip["start_ms"].as_u64().unwrap_or(0),
                clip["end_ms"].as_u64().unwrap_or(0),
            );
            rendu::animation(&source, plage, &fond, &masque, cadre, &dossier.join(nom))?;
            noms.push(nom.to_string());
        }
    }
    let mut liens = serde_json::Map::new();
    for paquet in noms.chunks(PAQUET_LIENS) {
        match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": paquet}))? {
            (200, corps) => liens.extend(corps["urls"].as_object().cloned().unwrap_or_default()),
            (statut, corps) => {
                return Err(format!("liens refusés ({statut}) : {}", corps["message"]));
            }
        }
    }
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join(nom))?;
    }
    match plateforme.appel(&format!("/jobs/{id}/complete"), json!({"files": noms}))? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// L'adresse de la plateforme pour Chromium, et la règle qui la renvoie vers le vrai hôte : `http://app:8080` devient
/// `http://plateforme.interne:8080`, avec `plateforme.interne=app`.
fn alias_plateforme(adresse: &str) -> (String, Option<String>) {
    let Some((schema, reste)) = adresse.split_once("://") else {
        return (adresse.into(), None);
    };
    let (hote, suite) = reste
        .split_once(':')
        .or_else(|| reste.split_once('/'))
        .map_or((reste, ""), |(h, _)| (h, &reste[h.len()..]));
    if hote.contains('.') {
        return (adresse.into(), None); // Un vrai nom de domaine : rien à renvoyer.
    }
    (
        format!("{schema}://plateforme.interne{suite}"),
        Some(format!("plateforme.interne={hote}")),
    )
}

/// Les pistes de voix, le plan et la vidéo montée. Rend aussi où chaque voix commence, pour les sous-titres.
fn monter(
    plateforme: &Plateforme,
    dossier: &Path,
    source: &Path,
    filmes: &[montage::Chapitre],
    tache: &Value,
) -> Result<(PathBuf, montage::Plan, Vec<Value>), String> {
    let (mut fichiers, mut voix, mut parties) = (Vec::new(), Vec::new(), Vec::new());
    let tempo = tache["tempo"].as_f64().unwrap_or(1.0).clamp(0.75, 1.5);
    for (i, piste) in tache["tracks"].as_array().into_iter().flatten().enumerate() {
        let partie = match (piste["part"].as_str(), piste["step"].as_u64()) {
            (Some("introduction"), _) => montage::Partie::Introduction,
            (Some("conclusion"), _) => montage::Partie::Conclusion,
            (Some("step"), Some(etape)) => montage::Partie::Etape(etape),
            _ => return Err(format!("piste de voix illisible : {piste}")),
        };
        let fichier = dossier.join(format!("voix_{i}.wav"));
        recuperer(
            &plateforme.http,
            piste["url"].as_str().unwrap_or_default(),
            &fichier,
        )?;
        fichiers.push(fichier);
        // Le rythme demandé raccourcit ou allonge chaque voix d'autant : le plan suit la durée dite.
        voix.push((
            partie,
            (piste["duration_ms"].as_u64().unwrap_or(0) as f64 / tempo).round() as u64,
        ));
        parties.push(piste.clone());
    }
    let plan = montage::planifier(filmes, &voix);
    let carton = carton(plateforme, dossier, tache)?;
    // Les sous-titres incrustés, quand le créateur les veut dans l'image : les phrases de chaque voix, placée.
    let fichier_ass = dossier.join("sous_titres.ass");
    let incruste = match sous_titres::Style::lire(&tache["captions"]) {
        Some(style) => {
            let cues: Vec<_> = parties
                .iter()
                .zip(&plan.voix)
                .zip(&voix)
                .flat_map(|((p, debut), (_, duree))| {
                    sous_titres::phrases(p["text"].as_str().unwrap_or_default(), *debut, *duree)
                })
                .collect();
            fs::write(&fichier_ass, sous_titres::ass(&cues, &style)).map_err(|e| e.to_string())?;
            Some(fichier_ass.as_path())
        }
        None => None,
    };
    let video = dossier.join("montage.mp4");
    let marque = hyperframes::Marque::lire(&tache["brand"]);
    let (largeur, hauteur, _) = hls::sonder(source).unwrap_or((1920, 1080, 0));
    let mut intro_mp4: Option<PathBuf> = None;
    let mut outro_mp4: Option<(PathBuf, u64)> = None;
    if hyperframes::disponible().is_some() {
        if let (Some(titre), Some(premier)) = (
            tache["title"].as_str().filter(|t| !t.trim().is_empty()),
            plan.morceaux.first().filter(|m| m.avant > 0),
        ) {
            let dir_in = dossier.join("hf_intro");
            let logo = carton.as_ref().and_then(|c| c.logo.as_deref());
            let html = hyperframes::intro_html(
                titre,
                premier.avant,
                largeur.max(640),
                hauteur.max(360),
                logo.is_some(),
                &marque,
            );
            let out = dossier.join("hf_intro.mp4");
            if hyperframes::preparer_dossier(&dir_in, &html, logo).is_ok()
                && hyperframes::rendre_mp4(&dir_in, &out, 30).is_ok()
            {
                intro_mp4 = Some(out);
            }
        }
        if let (Some(titre), Some((_, d_outro))) = (
            tache["title"].as_str().filter(|t| !t.trim().is_empty()),
            voix.iter().find(|(p, _)| *p == montage::Partie::Conclusion),
        ) {
            let duree_outro = 300 + *d_outro + 400;
            let dir_out = dossier.join("hf_outro");
            let logo = carton.as_ref().and_then(|c| c.logo.as_deref());
            let html = hyperframes::outro_html(
                titre,
                duree_outro,
                largeur.max(640),
                hauteur.max(360),
                logo.is_some(),
                &marque,
            );
            let out = dossier.join("hf_outro.mp4");
            if hyperframes::preparer_dossier(&dir_out, &html, logo).is_ok()
                && hyperframes::rendre_mp4(&dir_out, &out, 30).is_ok()
            {
                outro_mp4 = Some((out, duree_outro));
            }
        }
    }
    let rendu = montage::Rendu {
        tempo: Some(tempo),
        sous_titres: incruste,
        intro_video: intro_mp4.as_deref(),
        outro_video: outro_mp4.as_ref().map(|(p, d)| (p.as_path(), *d)),
    };
    montage::monter(source, &fichiers, carton.as_ref(), &plan, &video, &rendu)?;
    let placements = parties
        .iter()
        .zip(&plan.voix)
        .zip(&voix)
        .map(|((p, debut), (_, duree))| json!({"part": p["part"], "step": p["step"], "start_ms": debut, "duration_ms": duree}))
        .collect();
    Ok((video, plan, placements))
}

/// L'écran de titre, pendant l'introduction : le titre du tuto, et le logo de l'entreprise s'il y en a un.
fn carton(
    plateforme: &Plateforme,
    dossier: &Path,
    tache: &Value,
) -> Result<Option<montage::Carton>, String> {
    let Some(titre) = tache["title"].as_str().filter(|t| !t.trim().is_empty()) else {
        return Ok(None);
    };
    let mut lignes = Vec::new();
    for (i, ligne) in montage::couper(titre).into_iter().enumerate() {
        let fichier = dossier.join(format!("titre_{i}.txt"));
        fs::write(&fichier, ligne).map_err(|e| e.to_string())?;
        lignes.push(fichier);
    }
    let logo = match tache["logo_url"].as_str() {
        Some(url) => {
            let fichier = dossier.join("logo.png");
            recuperer(&plateforme.http, url, &fichier)?;
            Some(fichier)
        }
        None => None,
    };
    Ok(Some(montage::Carton { lignes, logo }))
}

/// L'aperçu d'une retouche (23/11), en quelques secondes : l'écran de titre, et l'image d'une étape avec une phrase
/// de sous-titre au style choisi. Rien n'est monté ; les deux images partent dans le stockage.
fn apercevoir(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    let prefixe = tache["prefix"]
        .as_str()
        .filter(|p| {
            !p.is_empty()
                && p.len() <= 16
                && p.bytes()
                    .all(|o| o.is_ascii_lowercase() || o.is_ascii_digit() || o == b'_')
        })
        .ok_or("aperçu sans préfixe sûr")?;
    fs::create_dir_all(dossier).map_err(|e| e.to_string())?;
    let source = dossier.join("source.mp4");
    telecharger(
        &plateforme.http,
        tache["source_url"].as_str().unwrap_or_default(),
        &source,
        tache,
    )?;
    let ff = |args: Vec<String>| {
        hls::ffmpeg(
            &[
                vec![
                    "-hide_banner".into(),
                    "-loglevel".into(),
                    "error".into(),
                    "-y".into(),
                ],
                args,
            ]
            .concat(),
        )
    };
    let mut noms = Vec::new();

    if let Some(c) = carton(plateforme, dossier, tache)? {
        let nom = format!("{prefixe}title.png");
        let dst = dossier.join(&nom);
        let mut fait_hf = false;
        if hyperframes::disponible().is_some() {
            if let Some(titre) = tache["title"].as_str().filter(|t| !t.trim().is_empty()) {
                let (largeur, hauteur, _) = hls::sonder(&source).unwrap_or((1920, 1080, 0));
                let marque = hyperframes::Marque::lire(&tache["brand"]);
                let dir_in = dossier.join("hf_preview_title");
                let html = hyperframes::intro_html(
                    titre,
                    3000,
                    largeur.max(640),
                    hauteur.max(360),
                    c.logo.is_some(),
                    &marque,
                );
                if hyperframes::preparer_dossier(&dir_in, &html, c.logo.as_deref()).is_ok()
                    && hyperframes::instantanes(&dir_in, &[1.5], std::slice::from_ref(&dst)).is_ok()
                {
                    fait_hf = true;
                }
            }
        }
        if !fait_hf {
            let mut args = vec!["-i".into(), source.display().to_string()];
            let graphe = match &c.logo {
                Some(logo) => {
                    args.extend(["-i".into(), logo.display().to_string()]);
                    format!(
                        "[0:v]trim=end_frame=1,{}[c0];{}",
                        montage::ecran_titre(&c),
                        montage::poser_logo(1, "c0", "t0")
                    )
                }
                None => format!("[0:v]trim=end_frame=1,{}[t0]", montage::ecran_titre(&c)),
            };
            args.extend([
                "-filter_complex".into(),
                graphe,
                "-map".into(),
                "[t0]".into(),
                "-frames:v".into(),
                "1".into(),
            ]);
            args.push(dst.display().to_string());
            ff(args)?;
        }
        noms.push(nom);
    }

    let style =
        sous_titres::Style::lire(&tache["captions"]).ok_or("aperçu sans style de sous-titres")?;
    let ass = dossier.join("apercu.ass");
    fs::write(
        &ass,
        sous_titres::ass(
            &[(
                0,
                60_000,
                tache["sample"].as_str().unwrap_or_default().to_string(),
            )],
            &style,
        ),
    )
    .map_err(|e| e.to_string())?;
    let nom = format!("{prefixe}caption.png");
    let instant = tache["frame_ms"].as_u64().unwrap_or(0) as f64 / 1000.0;
    ff(vec![
        "-ss".into(),
        format!("{instant:.3}"),
        "-i".into(),
        source.display().to_string(),
        "-vf".into(),
        format!("subtitles=filename={}", ass.display()),
        "-frames:v".into(),
        "1".into(),
        dossier.join(&nom).display().to_string(),
    ])?;
    noms.push(nom);

    let liens = match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": noms}))? {
        (200, corps) => corps["urls"].as_object().cloned().unwrap_or_default(),
        (statut, corps) => return Err(format!("liens refusés ({statut}) : {}", corps["message"])),
    };
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join(nom))?;
    }
    match plateforme.appel(&format!("/jobs/{id}/complete"), json!({"files": noms}))? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// Télécharge les visuels et plans vidéo IA (`assets/<nom>.mp4`, `.svg`, `.png`) depuis le stockage interne dans `hf/assets/`.
/// Pour chaque `.mp4` : extrait une image poster (`<nom>.mp4.poster.jpg`) pour les aperçus QA/Vision,
/// et adapte en douceur sa durée si la scène Audio-First est plus longue que le clip (ralenti cinéma ou boucle propre).
fn telecharger_assets_2d(plateforme: &Plateforme, dir_hf: &Path, tache: &Value) -> Result<(), String> {
    let Some(liste) = tache["assets"].as_array().filter(|a| !a.is_empty()) else {
        return Ok(());
    };
    let dir_assets = dir_hf.join("assets");
    fs::create_dir_all(&dir_assets).map_err(|e| e.to_string())?;
    let dir_scenes_assets = dir_hf.join("scenes").join("assets");
    let a_scenes = dir_hf.join("scenes").is_dir();
    if a_scenes {
        let _ = fs::create_dir_all(&dir_scenes_assets);
    }
    let mut svgs: Vec<(String, String)> = Vec::new();
    for item in liste.iter().take(64) {
        let Some(nom) = item["name"].as_str().filter(|n| {
            !n.is_empty()
                && n.len() <= 64
                && !n.contains("..")
                && n.bytes().all(|b| {
                    b.is_ascii_lowercase()
                        || b.is_ascii_digit()
                        || matches!(b, b'_' | b'-' | b'.')
                })
        }) else {
            continue;
        };
        let Some(url) = item["url"].as_str().filter(|u| !u.is_empty()) else {
            continue;
        };
        let chemin = dir_assets.join(nom);
        recuperer(&plateforme.http, url, &chemin)?;
        if nom.ends_with(".mp4") {
            preparer_clip_video_ia(&chemin, nom, tache);
        } else {
            if a_scenes {
                let _ = fs::copy(&chemin, dir_scenes_assets.join(nom));
            }
            if nom.ends_with(".svg") {
                if let Ok(contenu) = fs::read_to_string(&chemin) {
                    svgs.push((nom.to_string(), contenu));
                }
            }
        }
    }
    if !svgs.is_empty() {
        let index = dir_hf.join("index.html");
        if let Ok(mut html) = fs::read_to_string(&index) {
            let mut modifie = false;
            for (nom, svg) in &svgs {
                for motif in [
                    format!(r#"<div data-inline-svg="assets/{nom}"></div>"#),
                    format!(r#"<div data-inline-svg='assets/{nom}'></div>"#),
                ] {
                    if html.contains(&motif) {
                        html = html.replace(&motif, &format!(r#"<div class="inline-svg" data-inline-svg="assets/{nom}">{svg}</div>"#));
                        modifie = true;
                    }
                }
            }
            if modifie {
                let _ = fs::write(&index, html);
            }
        }
    }
    Ok(())
}

/// Prépare un clip vidéo IA téléchargé : extrait son poster haute netteté (`<nom>.mp4.poster.jpg`)
/// et l'adapte automatiquement si la scène Audio-First dure plus longtemps que le clip (zéro image figée).
fn preparer_clip_video_ia(chemin: &Path, nom: &str, tache: &Value) {
    let (_, _, clip_ms) = hls::sonder(chemin).unwrap_or((1920, 1080, 6000));
    let poster = chemin.with_file_name(format!("{nom}.poster.jpg"));
    let poster_s = ((clip_ms as f64 / 1000.0) * 0.40).clamp(0.2, 4.0);
    let _ = hls::ffmpeg(&[
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-ss".into(),
        format!("{poster_s:.2}"),
        "-i".into(),
        chemin.display().to_string(),
        "-frames:v".into(),
        "1".into(),
        "-q:v".into(),
        "2".into(),
        poster.display().to_string(),
    ]);

    // Trouve la durée cible maximale parmi les scènes utilisant `assets/<nom>`
    let ref_path = format!("assets/{nom}");
    let timing_scenes = tache["audio_timing"]["scenes"].as_array();
    let mut target_ms: u64 = 0;
    if let Some(scenes) = tache["scenes_html"].as_array() {
        for (idx, sc) in scenes.iter().enumerate() {
            let uses = sc["video_asset"].as_str() == Some(ref_path.as_str())
                || sc["html"].as_str().is_some_and(|h| h.to_ascii_lowercase().contains(&ref_path));
            if uses {
                if let Some(d) = timing_scenes.and_then(|arr| arr.get(idx)).and_then(|v| v["duration"].as_u64()) {
                    target_ms = target_ms.max(d);
                }
            }
        }
    }
    if target_ms <= clip_ms + 250 || clip_ms < 1000 {
        return;
    }
    let tmp = chemin.with_file_name(format!("ext_{nom}"));
    let ratio = target_ms as f64 / clip_ms as f64;
    let target_s = (target_ms as f64 / 1000.0) + 0.5;
    let res = if ratio <= 1.38 {
        hls::ffmpeg(&[
            "-hide_banner".into(),
            "-loglevel".into(),
            "error".into(),
            "-y".into(),
            "-i".into(),
            chemin.display().to_string(),
            "-an".into(),
            "-vf".into(),
            format!("setpts={ratio:.4}*PTS"),
            "-c:v".into(),
            "libx264".into(),
            "-preset".into(),
            "veryfast".into(),
            "-crf".into(),
            "18".into(),
            "-pix_fmt".into(),
            "yuv420p".into(),
            "-movflags".into(),
            "+faststart".into(),
            tmp.display().to_string(),
        ])
    } else {
        hls::ffmpeg(&[
            "-hide_banner".into(),
            "-loglevel".into(),
            "error".into(),
            "-y".into(),
            "-stream_loop".into(),
            "-1".into(),
            "-i".into(),
            chemin.display().to_string(),
            "-an".into(),
            "-t".into(),
            format!("{target_s:.2}"),
            "-c:v".into(),
            "libx264".into(),
            "-preset".into(),
            "veryfast".into(),
            "-crf".into(),
            "18".into(),
            "-pix_fmt".into(),
            "yuv420p".into(),
            "-movflags".into(),
            "+faststart".into(),
            tmp.display().to_string(),
        ])
    };
    if res.is_ok() && fs::metadata(&tmp).is_ok_and(|m| m.len() > 5000) {
        let _ = fs::rename(&tmp, chemin);
    } else {
        let _ = fs::remove_file(&tmp);
    }
}

/// Prépare un dossier HyperFrames à partir soit de scènes modulaires (`scenes_html`), soit d'un HTML monolithique.
fn preparer_composition_2d(dir_hf: &Path, tache: &Value, logo: Option<&Path>) -> Result<(), String> {
    if let Some(arr) = tache["scenes_html"].as_array().filter(|a| !a.is_empty()) {
        let mut scenes = Vec::with_capacity(arr.len());
        for (idx, item) in arr.iter().enumerate() {
            let num = item["step"].as_u64().map(|v| v as usize).unwrap_or(idx + 1);
            let html = item["html"].as_str().unwrap_or_default().to_string();
            let tr = item["transition"].as_str().unwrap_or("wipe_left").to_string();
            let video_asset = item["video_asset"].as_str().map(str::to_string);
            scenes.push(hyperframes::SceneModulaire {
                num,
                html,
                transition: tr,
                video_asset,
            });
        }
        return hyperframes::preparer_scenes_modulaires(dir_hf, &scenes, &tache["audio_timing"], logo);
    }
    let html_brut = tache["html"].as_str().unwrap_or_default();
    hyperframes::verifier_html(html_brut)?;
    let html = hyperframes::injecter_studio_meta(
        html_brut,
        &tache["audio_timing"],
        &tache["word_timings"],
        &tache["music_timing"],
    );
    hyperframes::preparer_dossier(dir_hf, &html, logo)
}

/// Résout les bruitages SFX demandés (`click`, `pop`, `whoosh`, `swoosh`, `chime`, `success`, `typing`, `tick`).
fn resoudre_sfx(tache: &Value, duree_ms: u64) -> Vec<(PathBuf, u64, f64)> {
    let dir_sfx = std::env::var("HYPERFRAMES_SFX_DIR").unwrap_or_else(|_| "/opt/hyperframes/sfx".into());
    let base = Path::new(&dir_sfx);
    let mut out = Vec::new();
    for item in tache["sfx"].as_array().into_iter().flatten().take(40) {
        let Some(kind) = item["kind"].as_str() else {
            continue;
        };
        if !matches!(
            kind,
            "click" | "pop" | "whoosh" | "swoosh" | "chime" | "success" | "typing" | "tick"
        ) {
            continue;
        }
        let wav = base.join(format!("{kind}.wav"));
        if !wav.exists() {
            continue;
        }
        let at_ms = item["at_ms"].as_u64().unwrap_or(0).min(duree_ms.saturating_sub(50));
        let vol = item["volume"].as_f64().unwrap_or(0.38).clamp(0.05, 0.9);
        out.push((wav, at_ms, vol));
    }
    out
}

/// L'aperçu d'une leçon 2D HyperFrames : images clés par scène + audit QA avant le rendu complet.
fn apercevoir_2d(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    let prefixe = tache["prefix"]
        .as_str()
        .filter(|p| {
            !p.is_empty()
                && p.len() <= 16
                && p.bytes()
                    .all(|o| o.is_ascii_lowercase() || o.is_ascii_digit() || o == b'_')
        })
        .ok_or("aperçu 2D sans préfixe sûr")?;
    fs::create_dir_all(dossier).map_err(|e| e.to_string())?;
    let logo = match tache["logo_url"].as_str() {
        Some(url) => {
            let f = dossier.join("logo.png");
            recuperer(&plateforme.http, url, &f)?;
            Some(f)
        }
        None => None,
    };
    let dir_hf = dossier.join("hf");
    preparer_composition_2d(&dir_hf, tache, logo.as_deref())?;
    telecharger_assets_2d(plateforme, &dir_hf, tache)?;
    let duree_s = (tache["duration_ms"].as_u64().unwrap_or(10_000).max(1000)) as f64 / 1000.0;
    let instants: Vec<f64> = tache["snapshots_s"]
        .as_array()
        .filter(|a| !a.is_empty())
        .map(|a| {
            a.iter()
                .filter_map(Value::as_f64)
                .map(|s| s.clamp(0.0, duree_s))
                .take(24)
                .collect()
        })
        .unwrap_or_else(|| vec![duree_s * 0.15, duree_s * 0.50, duree_s * 0.85]);
    let noms: Vec<String> = (1..=instants.len())
        .map(|i| format!("{prefixe}frame_{i}.png"))
        .collect();
    let largeur = (tache["width"].as_u64().unwrap_or(1920).clamp(360, 1920) as u32) & !1;
    let hauteur = (tache["height"].as_u64().unwrap_or(1080).clamp(360, 1920) as u32) & !1;
    let sorties: Vec<PathBuf> = noms.iter().map(|n| dossier.join(n)).collect();
    let qa = match hyperframes::auditer_et_capturer(&dir_hf, &instants, &sorties, largeur, hauteur) {
        Ok(rapport) => rapport,
        Err(e) => {
            eprintln!("qa-audit repli sur snapshot simple : {e}");
            hyperframes::instantanes(&dir_hf, &instants, &sorties)?;
            Value::Null
        }
    };

    let liens = match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": noms}))? {
        (200, corps) => corps["urls"].as_object().cloned().unwrap_or_default(),
        (statut, corps) => return Err(format!("liens refusés ({statut}) : {}", corps["message"])),
    };
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join(nom))?;
    }
    let corps_fin = if qa.is_null() {
        json!({"files": noms})
    } else {
        json!({"files": noms, "qa": qa})
    };
    match plateforme.appel(&format!("/jobs/{id}/complete"), corps_fin)? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// Le rendu complet d'une leçon 2D HyperFrames (Audio-First) : la composition est rendue à la durée exacte
/// des voix off (aucun gel d'image), puis mixée avec les voix normalisées + tapis musical studio + HLS chiffré.
fn rendre_2d(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    fs::create_dir_all(dossier.join("hls")).map_err(|e| e.to_string())?;
    let logo = match tache["logo_url"].as_str() {
        Some(url) => {
            let f = dossier.join("logo.png");
            recuperer(&plateforme.http, url, &f)?;
            Some(f)
        }
        None => None,
    };
    let dir_hf = dossier.join("hf");
    preparer_composition_2d(&dir_hf, tache, logo.as_deref())?;
    telecharger_assets_2d(plateforme, &dir_hf, tache)?;
    let fps = tache["fps"].as_u64().unwrap_or(60).clamp(15, 60) as u32;
    let largeur = (tache["width"].as_u64().unwrap_or(1920).clamp(360, 1920) as u32) & !1;
    let hauteur = (tache["height"].as_u64().unwrap_or(1080).clamp(360, 1920) as u32) & !1;
    let duree_plan_s = (tache["duration_ms"].as_u64().unwrap_or(10_000).max(1000)) as f64 / 1000.0;
    let motion_blur = tache["motion_blur"].as_bool().unwrap_or(false);
    let subframes = tache["motion_blur_subframes"]
        .as_u64()
        .map(|n| n.clamp(1, 8) as u32)
        .unwrap_or(if motion_blur { 3 } else { 1 });
    let html_brut = tache["html"].as_str().unwrap_or_default();
    let est_modulaire = tache["scenes_html"].as_array().is_some_and(|a| !a.is_empty());
    let est_cinema = !est_modulaire
        && (motion_blur
            || subframes > 1
            || largeur != 1920
            || hauteur != 1080
            || (html_brut.contains("window.seek") && !html_brut.contains("<video")));
    let brute = dossier.join("scene_2d.mp4");
    let cinema_qa_path = dossier.join("cinema_qa.json");
    if est_cinema {
        hyperframes::rendre_cinema_mp4(
            &dir_hf,
            &brute,
            duree_plan_s,
            fps,
            subframes,
            largeur,
            hauteur,
            Some(&cinema_qa_path),
        )?;
    } else {
        hyperframes::rendre_mp4(&dir_hf, &brute, fps)?;
    }
    let video_qa: Value = fs::read_to_string(&cinema_qa_path)
        .ok()
        .and_then(|s| serde_json::from_str(&s).ok())
        .unwrap_or(Value::Null);

    let soundtrack_wav = dossier.join("soundtrack.wav");
    let a_soundtrack = hyperframes::rendre_audio_web(&dir_hf, &soundtrack_wav)?;

    let lyria_mp3 = dossier.join("lyria_music.mp3");
    let a_musique = if let Some(url) = tache["music_track"]["url"].as_str().filter(|u| !u.is_empty()) {
        recuperer(&plateforme.http, url, &lyria_mp3)?;
        fs::metadata(&lyria_mp3).is_ok_and(|m| m.len() > 2000)
    } else {
        false
    };
    let piste_musique = a_musique.then(|| hyperframes::PisteMusique {
        chemin: lyria_mp3.as_path(),
        offset_s: tache["music_track"]["offset_s"].as_f64().unwrap_or(0.0).max(0.0),
        bpm: tache["music_track"]["bpm"].as_f64(),
        drop_s: tache["music_track"]["drop_s"].as_f64(),
        target_drop_s: tache["music_track"]["target_drop_s"].as_f64(),
    });

    let tempo = tache["tempo"].as_f64().unwrap_or(1.0).clamp(0.75, 1.5);
    let mut pistes = Vec::new();
    let mut debuts_ms = Vec::new();
    let mut placements = Vec::new();
    let mut cues = Vec::new();
    for (i, piste) in tache["tracks"].as_array().into_iter().flatten().enumerate() {
        let fichier = dossier.join(format!("voix_{i}.wav"));
        recuperer(
            &plateforme.http,
            piste["url"].as_str().unwrap_or_default(),
            &fichier,
        )?;
        let debut = piste["start_ms"].as_u64().unwrap_or(0);
        let duree = (piste["duration_ms"].as_u64().unwrap_or(0) as f64 / tempo).round() as u64;
        pistes.push(fichier);
        debuts_ms.push(debut);
        placements.push(json!({
            "part": piste["part"],
            "step": piste["step"],
            "start_ms": debut,
            "duration_ms": duree,
        }));
        cues.extend(sous_titres::phrases(
            piste["text"].as_str().unwrap_or_default(),
            debut,
            duree,
        ));
    }

    let (_, _, duree_video) = hls::sonder(&brute)?;
    let duree_ms = tache["duration_ms"].as_u64().unwrap_or(duree_video).max(duree_video);
    let fichier_ass = dossier.join("sous_titres.ass");
    let incruste = match sous_titres::Style::lire(&tache["captions"]) {
        Some(style) if !cues.is_empty() => {
            fs::write(&fichier_ass, sous_titres::ass(&cues, &style)).map_err(|e| e.to_string())?;
            Some(fichier_ass.as_path())
        }
        _ => None,
    };
    let sfx_events = resoudre_sfx(tache, duree_ms);
    let tapis_musical = tache["music_bed"]
        .as_bool()
        .unwrap_or(!a_soundtrack && !a_musique && !pistes.is_empty());
    let end_fade_s = tache["end_fade_s"].as_f64().unwrap_or(0.0).clamp(0.0, 10.0);
    let mut audio_qa = Value::Null;
    let finale = if !pistes.is_empty() || !sfx_events.is_empty() || incruste.is_some() || a_soundtrack || a_musique {
        let out = dossier.join("scene_2d_montee.mp4");
        if let Some(aqa) = hyperframes::monter_2d(
            &brute,
            &pistes,
            &debuts_ms,
            &sfx_events,
            a_soundtrack.then_some(soundtrack_wav.as_path()),
            piste_musique.as_ref(),
            tapis_musical,
            duree_ms,
            Some(tempo),
            incruste,
            end_fade_s,
            &out,
        )? {
            audio_qa = aqa;
        }
        out
    } else {
        brute
    };

    let chapitres_finaux: Vec<(u64, u64, u64)> = tache["chapters"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|c| {
            let etape = c["step"].as_u64()?;
            let debut = c["start_ms"].as_u64()?.min(duree_ms);
            let fin = c["end_ms"].as_u64()?.min(duree_ms).max(debut);
            Some((etape, debut, fin))
        })
        .collect();
    let debuts: Vec<(u64, u64, u64)> = chapitres_finaux
        .iter()
        .map(|&(e, d, f)| (e, d, d + f.saturating_sub(d) / 2))
        .collect();
    let prefixe = tache["prefix"].as_str().unwrap_or_default();
    let fait = hls::preparer(&finale, &dossier.join("hls"), &debuts, prefixe)?;

    let mp4_nom = format!("{prefixe}video.mp4");
    fs::copy(&finale, dossier.join("hls").join(&mp4_nom)).map_err(|e| e.to_string())?;
    let mut noms = fait.fichiers.clone();
    noms.push(mp4_nom.clone());
    let mut liens = serde_json::Map::new();
    for paquet in noms.chunks(PAQUET_LIENS) {
        match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": paquet}))? {
            (200, corps) => liens.extend(corps["urls"].as_object().cloned().unwrap_or_default()),
            (statut, corps) => {
                return Err(format!("liens refusés ({statut}) : {}", corps["message"]));
            }
        }
    }
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join("hls").join(nom))?;
    }

    let rendus: Vec<Value> = fait
        .rendus
        .iter()
        .map(|r| json!({"playlist": r.playlist, "height": r.hauteur, "width": r.largeur, "bandwidth": r.debit}))
        .collect();
    let corps = json!({
        "duration_ms": fait.duree_ms,
        "renditions": rendus,
        "poster": fait.apercu,
        "mp4": mp4_nom,
        "thumbnails": fait.miniatures.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "guide": fait.guide.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "key": base64::engine::general_purpose::STANDARD.encode(fait.cle),
        "chapters": chapitres_finaux.iter().map(|&(e, d, f)| json!({
            "step": e,
            "start_ms": d.min(fait.duree_ms),
            "end_ms": f.min(fait.duree_ms),
        })).collect::<Vec<_>>(),
        "placements": placements,
        "render_qa": json!({
            "video": video_qa,
            "audio": audio_qa,
        }),
    });
    match plateforme.appel(&format!("/jobs/{id}/complete"), corps)? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// Une piste de voix, par un lien signé : quelques Mo au plus.
fn recuperer(http: &Agent, url: &str, fichier: &Path) -> Result<(), String> {
    let mut reponse = http
        .get(url)
        .call()
        .map_err(|e| format!("voix injoignable : {e}"))?;
    if !reponse.status().is_success() {
        return Err(format!("voix refusée : {}", reponse.status()));
    }
    let octets = reponse
        .body_mut()
        .with_config()
        .limit(128 << 20)
        .read_to_vec()
        .map_err(|e| format!("voix coupée : {e}"))?;
    fs::write(fichier, octets).map_err(|e| e.to_string())
}

/// Assemblage partiel par chapitre (Lot 8, PR 2) : conserve les chapitres intacts de la vidéo
/// publiée, insère uniquement les chapitres refilmés, téléverse le nouveau master puis génère le HLS.
fn episser(plateforme: &Plateforme, dossier: &Path, tache: &Value) -> Result<(), String> {
    let id = tache["id"].as_str().unwrap_or_default();
    fs::create_dir_all(dossier.join("hls")).map_err(|e| e.to_string())?;

    let base_source = dossier.join("base_source.mp4");
    telecharger_verifie(
        &plateforme.http,
        tache["base_source_url"].as_str().unwrap_or_default(),
        &base_source,
        tache["base_size"].as_u64(),
        tache["base_sha256"].as_str(),
    )?;
    let patch_source = dossier.join("patch_source.mp4");
    telecharger_verifie(
        &plateforme.http,
        tache["patch_source_url"].as_str().unwrap_or_default(),
        &patch_source,
        tache["patch_size"].as_u64(),
        tache["patch_sha256"].as_str(),
    )?;

    let lire_chapitres = |cle: &str| -> Vec<montage::Chapitre> {
        tache[cle]
            .as_array()
            .into_iter()
            .flatten()
            .filter_map(|c| {
                Some(montage::Chapitre {
                    etape: c["step"].as_u64()?,
                    debut: c["start_ms"].as_u64()?,
                    fin: c["end_ms"].as_u64()?,
                    clic: c["click_ms"].as_u64(),
                    pause: c["pause_ms"].as_u64().unwrap_or(0).min(10_000),
                })
            })
            .collect()
    };
    let base_chapitres = lire_chapitres("base_chapters");
    let patch_chapitres = lire_chapitres("patch_chapters");
    let plan = epissure::planifier_epissure(&base_chapitres, &patch_chapitres)?;

    let master = dossier.join("merged_source.mp4");
    let (merged_size, merged_sha256) = epissure::epissoyer(&base_source, &patch_source, &plan, &master)?;

    if let Some(upload_url) = tache["merged_source_upload_url"].as_str().filter(|u| !u.is_empty()) {
        envoyer(&plateforme.http, upload_url, &master)?;
    }

    let debuts: Vec<(u64, u64, u64)> = plan
        .chapitres
        .iter()
        .map(|c| {
            (
                c.etape,
                c.debut,
                c.clic.unwrap_or(c.fin.saturating_sub(150).max(c.debut)),
            )
        })
        .collect();
    let prefixe = tache["prefix"].as_str().unwrap_or_default();
    let fait = hls::preparer(&master, &dossier.join("hls"), &debuts, prefixe)?;

    let noms = fait.fichiers.clone();
    let mut liens = serde_json::Map::new();
    for paquet in noms.chunks(PAQUET_LIENS) {
        match plateforme.appel(&format!("/jobs/{id}/uploads"), json!({"files": paquet}))? {
            (200, corps) => liens.extend(corps["urls"].as_object().cloned().unwrap_or_default()),
            (statut, corps) => {
                return Err(format!("liens refusés ({statut}) : {}", corps["message"]));
            }
        }
    }
    for nom in &noms {
        let url = liens
            .get(nom)
            .and_then(Value::as_str)
            .ok_or(format!("pas de lien pour {nom}"))?;
        envoyer(&plateforme.http, url, &dossier.join("hls").join(nom))?;
    }

    let rendus: Vec<Value> = fait
        .rendus
        .iter()
        .map(|r| json!({"playlist": r.playlist, "height": r.hauteur, "width": r.largeur, "bandwidth": r.debit}))
        .collect();
    let chapitres_json: Vec<Value> = plan
        .chapitres
        .iter()
        .map(|c| {
            let mut ch = json!({
                "step": c.etape,
                "start_ms": c.debut.min(fait.duree_ms),
                "end_ms": c.fin.min(fait.duree_ms).max(c.debut.min(fait.duree_ms)),
            });
            if let Some(k) = c.clic {
                ch["click_ms"] = json!(k.min(fait.duree_ms));
            }
            ch
        })
        .collect();
    let corps = json!({
        "duration_ms": fait.duree_ms,
        "renditions": rendus,
        "poster": fait.apercu,
        "thumbnails": fait.miniatures.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "guide": fait.guide.iter().map(|(etape, nom)| (etape.to_string(), json!(nom))).collect::<serde_json::Map<_, _>>(),
        "key": base64::engine::general_purpose::STANDARD.encode(fait.cle),
        "chapters": chapitres_json,
        "merged_size": merged_size,
        "merged_sha256": merged_sha256,
    });
    match plateforme.appel(&format!("/jobs/{id}/complete"), corps)? {
        (200, _) => Ok(()),
        (statut, corps) => Err(format!("résultat refusé ({statut}) : {}", corps["message"])),
    }
}

/// La source, par un lien signé, vérifiée : la taille et l'empreinte que le poste a annoncées.
fn telecharger(http: &Agent, url: &str, fichier: &Path, tache: &Value) -> Result<(), String> {
    telecharger_verifie(http, url, fichier, tache["size"].as_u64(), tache["sha256"].as_str())
}

fn telecharger_verifie(
    http: &Agent,
    url: &str,
    fichier: &Path,
    taille_attendue: Option<u64>,
    sha_attendu: Option<&str>,
) -> Result<(), String> {
    let mut reponse = http
        .get(url)
        .call()
        .map_err(|e| format!("source injoignable : {e}"))?;
    if !reponse.status().is_success() {
        return Err(format!("source refusée : {}", reponse.status()));
    }
    let mut lecteur = reponse.body_mut().with_config().limit(u64::MAX).reader();
    let mut sortie = File::create(fichier).map_err(|e| e.to_string())?;
    let mut empreinte = Sha256::new();
    let mut tampon = vec![0u8; 1 << 20];
    let mut total = 0u64;
    loop {
        let lus = lecteur
            .read(&mut tampon)
            .map_err(|e| format!("source coupée : {e}"))?;
        if lus == 0 {
            break;
        }
        empreinte.update(&tampon[..lus]);
        sortie
            .write_all(&tampon[..lus])
            .map_err(|e| e.to_string())?;
        total += lus as u64;
    }
    let hex: String = empreinte
        .finalize()
        .iter()
        .map(|o| format!("{o:02x}"))
        .collect();
    if Some(total) != taille_attendue || Some(hex.as_str()) != sha_attendu {
        return Err("la source ne correspond pas à ce que le poste a annoncé".into());
    }
    Ok(())
}

fn envoyer(http: &Agent, url: &str, fichier: &Path) -> Result<(), String> {
    let type_mime = match fichier.extension().and_then(|e| e.to_str()) {
        Some("m3u8") => "application/vnd.apple.mpegurl",
        Some("ts") => "video/mp2t",
        Some("jpg") => "image/jpeg",
        Some("png") => "image/png",
        Some("pdf") => "application/pdf",
        Some("mp4") => "video/mp4",
        _ => "application/octet-stream",
    };
    let octets = fs::read(fichier).map_err(|e| e.to_string())?;
    for essai in 1..=3 {
        match http.put(url).content_type(type_mime).send(&octets[..]) {
            Ok(r) if r.status().is_success() => return Ok(()),
            Ok(r) if essai == 3 => {
                return Err(format!(
                    "{} refusé par le stockage : {}",
                    fichier.display(),
                    r.status()
                ));
            }
            Err(e) if essai == 3 => return Err(format!("{} non envoyé : {e}", fichier.display())),
            _ => sleep(Duration::from_secs(2 * essai)),
        }
    }
    Ok(())
}

/// Des octets vraiment aléatoires, du noyau : la clé et le vecteur des segments.
pub fn aleatoire<const N: usize>() -> io::Result<[u8; N]> {
    let mut octets = [0u8; N];
    File::open("/dev/urandom")?.read_exact(&mut octets)?;
    Ok(octets)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn la_plateforme_sous_un_nom_que_chrome_ne_force_pas_en_https() {
        assert_eq!(
            alias_plateforme("http://app:8080"),
            (
                "http://plateforme.interne:8080".into(),
                Some("plateforme.interne=app".into())
            )
        );
        assert_eq!(
            alias_plateforme("https://plateforme.example.com"),
            ("https://plateforme.example.com".into(), None)
        );
    }
}
