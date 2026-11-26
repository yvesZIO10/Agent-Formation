//! Assemblage incrémental par chapitre (Lot 8, PR 2) : lorsqu'un logiciel évolue et que seuls
//! certains chapitres ont été refilmés, on conserve les segments intacts de la vidéo d'origine
//! et on ne remplace que les chapitres modifiés, en recalculant les timecodes et les clics.
use std::collections::HashMap;
use std::fs::File;
use std::io::Read;
use std::path::Path;

use sha2::{Digest, Sha256};

use crate::montage::Chapitre;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Origine {
    Base,
    Rustine,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct SegmentEpissure {
    pub origine: Origine,
    pub etape: u64,
    pub debut_source_ms: u64,
    pub fin_source_ms: u64,
    pub clic_source_ms: Option<u64>,
}

#[derive(Debug, PartialEq)]
pub struct PlanEpissure {
    pub segments: Vec<SegmentEpissure>,
    pub chapitres: Vec<Chapitre>,
    pub duree_ms: u64,
}

/// Construit le plan d'assemblage en conservant l'ordre des chapitres d'origine et en
/// substituant uniquement les chapitres présents dans `rustines`.
pub fn planifier_epissure(base: &[Chapitre], rustines: &[Chapitre]) -> Result<PlanEpissure, String> {
    if base.is_empty() {
        return Err("aucun chapitre de référence pour l'assemblage partiel".into());
    }
    if rustines.is_empty() {
        return Err("aucun chapitre refilmé à insérer".into());
    }

    let mut par_etape: HashMap<u64, Chapitre> = HashMap::new();
    for &r in rustines {
        if r.fin <= r.debut {
            return Err(format!("chapitre refilmé {} de durée nulle", r.etape));
        }
        par_etape.insert(r.etape, r);
    }

    let mut segments = Vec::with_capacity(base.len() + rustines.len());
    let mut chapitres = Vec::with_capacity(base.len() + rustines.len());
    let mut curseur: u64 = 0;
    let mut consommes: HashMap<u64, bool> = HashMap::new();

    for &orig in base {
        let (origine, choisi) = match par_etape.get(&orig.etape) {
            Some(&patch) => {
                consommes.insert(orig.etape, true);
                (Origine::Rustine, patch)
            }
            None => (Origine::Base, orig),
        };
        let longueur = choisi.fin.saturating_sub(choisi.debut);
        if longueur == 0 {
            continue;
        }
        let clic = choisi
            .clic
            .map(|k| curseur + k.saturating_sub(choisi.debut).min(longueur));
        segments.push(SegmentEpissure {
            origine,
            etape: choisi.etape,
            debut_source_ms: choisi.debut,
            fin_source_ms: choisi.fin,
            clic_source_ms: choisi.clic,
        });
        chapitres.push(Chapitre {
            etape: choisi.etape,
            debut: curseur,
            fin: curseur + longueur,
            clic,
            pause: orig.pause,
        });
        curseur += longueur;
    }

    // Si de nouveaux chapitres ont été ajoutés par la rustine en fin de scénario, on les ajoute dans l'ordre.
    let mut ajouts: Vec<Chapitre> = rustines
        .iter()
        .copied()
        .filter(|r| !consommes.contains_key(&r.etape))
        .collect();
    ajouts.sort_by_key(|r| r.etape);
    for patch in ajouts {
        let longueur = patch.fin.saturating_sub(patch.debut);
        if longueur == 0 {
            continue;
        }
        let clic = patch
            .clic
            .map(|k| curseur + k.saturating_sub(patch.debut).min(longueur));
        segments.push(SegmentEpissure {
            origine: Origine::Rustine,
            etape: patch.etape,
            debut_source_ms: patch.debut,
            fin_source_ms: patch.fin,
            clic_source_ms: patch.clic,
        });
        chapitres.push(Chapitre {
            etape: patch.etape,
            debut: curseur,
            fin: curseur + longueur,
            clic,
            pause: patch.pause,
        });
        curseur += longueur;
    }

    if segments.is_empty() || curseur == 0 {
        return Err("l'assemblage partiel ne produit aucun segment".into());
    }

    Ok(PlanEpissure {
        segments,
        chapitres,
        duree_ms: curseur,
    })
}

/// Assemble les segments intacts de `base` et les chapitres refilmés de `rustine` en un master MP4
/// homogène (même résolution, SAR=1, yuv420p) et retourne `(taille_octets, sha256_hex)`.
pub fn epissoyer(
    base: &Path,
    rustine: &Path,
    plan: &PlanEpissure,
    sortie: &Path,
) -> Result<(u64, String), String> {
    let (largeur, hauteur, _) = crate::hls::sonder(base)?;
    let w = (largeur & !1).max(2);
    let h = (hauteur & !1).max(2);
    let sec = |ms: u64| format!("{:.3}", ms as f64 / 1000.0);

    let mut filtres = Vec::with_capacity(plan.segments.len() + 1);
    let mut entrees = String::new();
    for (i, seg) in plan.segments.iter().enumerate() {
        let idx = match seg.origine {
            Origine::Base => 0,
            Origine::Rustine => 1,
        };
        let norm = match seg.origine {
            Origine::Base => "setsar=1,format=yuv420p".to_string(),
            Origine::Rustine => format!(
                "scale={w}:{h}:force_original_aspect_ratio=decrease,pad={w}:{h}:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1,format=yuv420p"
            ),
        };
        filtres.push(format!(
            "[{idx}:v]trim=start={}:end={},setpts=PTS-STARTPTS,{norm}[s{i}]",
            sec(seg.debut_source_ms),
            sec(seg.fin_source_ms),
        ));
        entrees.push_str(&format!("[s{i}]"));
    }
    filtres.push(format!(
        "{entrees}concat=n={}:v=1:a=0,format=yuv420p[v]",
        plan.segments.len()
    ));

    let args: Vec<String> = vec![
        "-hide_banner".into(),
        "-loglevel".into(),
        "error".into(),
        "-y".into(),
        "-i".into(),
        base.display().to_string(),
        "-i".into(),
        rustine.display().to_string(),
        "-filter_complex".into(),
        filtres.join(";"),
        "-map".into(),
        "[v]".into(),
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
        sortie.display().to_string(),
    ];
    crate::hls::ffmpeg(&args)?;

    let mut fichier = File::open(sortie).map_err(|e| format!("sortie épissure illisible : {e}"))?;
    let mut hasher = Sha256::new();
    let mut buf = vec![0u8; 1 << 16];
    let mut taille = 0u64;
    loop {
        let n = fichier
            .read(&mut buf)
            .map_err(|e| format!("lecture épissure : {e}"))?;
        if n == 0 {
            break;
        }
        hasher.update(&buf[..n]);
        taille += n as u64;
    }
    let hex: String = hasher.finalize().iter().map(|b| format!("{b:02x}")).collect();

    Ok((taille, hex))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ch(etape: u64, debut: u64, fin: u64, clic: Option<u64>) -> Chapitre {
        Chapitre {
            etape,
            debut,
            fin,
            clic,
            pause: 0,
        }
    }

    #[test]
    fn remplace_un_chapitre_intermediaire_et_decale_les_suivants() {
        let base = [
            ch(1, 0, 3000, Some(1000)),
            ch(2, 3000, 7000, Some(5000)),
            ch(3, 7000, 11000, Some(9500)),
        ];
        // Chapitre 2 refilmé : dure maintenant 6500 ms au lieu de 4000 ms, clic à 2200 ms.
        let rustines = [ch(2, 0, 6500, Some(2200))];
        let plan = planifier_epissure(&base, &rustines).expect("plan valide");

        assert_eq!(plan.duree_ms, 13_500);
        assert_eq!(plan.segments.len(), 3);
        assert_eq!(plan.segments[0].origine, Origine::Base);
        assert_eq!(plan.segments[1].origine, Origine::Rustine);
        assert_eq!(plan.segments[2].origine, Origine::Base);
        assert_eq!(plan.chapitres[0], ch(1, 0, 3000, Some(1000)));
        assert_eq!(plan.chapitres[1], ch(2, 3000, 9500, Some(5200)));
        assert_eq!(plan.chapitres[2], ch(3, 9500, 13_500, Some(12_000)));
    }

    #[test]
    fn remplace_plusieurs_chapitres_non_contigus_et_conserve_les_pauses() {
        let base = [
            Chapitre {
                pause: 500,
                ..ch(1, 0, 2000, None)
            },
            ch(2, 2000, 5000, Some(3000)),
            ch(3, 5000, 8000, Some(6000)),
            ch(4, 8000, 10_000, None),
        ];
        let rustines = [ch(1, 0, 1500, Some(400)), ch(3, 1500, 5500, Some(2500))];
        let plan = planifier_epissure(&base, &rustines).expect("plan valide");

        assert_eq!(plan.duree_ms, 10_500);
        assert_eq!(
            plan.segments
                .iter()
                .map(|s| (s.etape, s.origine))
                .collect::<Vec<_>>(),
            vec![
                (1, Origine::Rustine),
                (2, Origine::Base),
                (3, Origine::Rustine),
                (4, Origine::Base),
            ]
        );
        assert_eq!(plan.chapitres[0].pause, 500);
        assert_eq!(plan.chapitres[0].clic, Some(400));
        assert_eq!(plan.chapitres[2].debut, 4500);
        assert_eq!(plan.chapitres[2].fin, 8500);
        assert_eq!(plan.chapitres[2].clic, Some(5500));
        assert_eq!(plan.chapitres[3].debut, 8500);
        assert_eq!(plan.chapitres[3].fin, 10_500);
    }

    #[test]
    fn refuse_un_plan_sans_rustine() {
        let base = [ch(1, 0, 3000, None)];
        assert!(planifier_epissure(&base, &[]).is_err());
        assert!(planifier_epissure(&[], &base).is_err());
    }

    #[test]
    fn epissoyer_reconstruit_un_mp4_valide_avec_ffmpeg() {
        let dir = std::env::temp_dir().join(format!("epissure_test_{}", std::process::id()));
        let _ = std::fs::create_dir_all(&dir);
        let base_mp4 = dir.join("base.mp4");
        let patch_mp4 = dir.join("patch.mp4");
        let out_mp4 = dir.join("merged.mp4");

        // Vidéo de base : 6 s (3 chapitres de 2 s) en 320x180 bleu.
        crate::hls::ffmpeg(&[
            "-hide_banner".into(), "-loglevel".into(), "error".into(), "-y".into(),
            "-f".into(), "lavfi".into(), "-i".into(), "color=c=blue:s=320x180:d=6:r=25".into(),
            "-c:v".into(), "libx264".into(), "-pix_fmt".into(), "yuv420p".into(),
            base_mp4.display().to_string(),
        ])
        .expect("base mp4");

        // Rustine chapitre 2 : 4 s en 320x180 vert.
        crate::hls::ffmpeg(&[
            "-hide_banner".into(), "-loglevel".into(), "error".into(), "-y".into(),
            "-f".into(), "lavfi".into(), "-i".into(), "color=c=green:s=320x180:d=4:r=25".into(),
            "-c:v".into(), "libx264".into(), "-pix_fmt".into(), "yuv420p".into(),
            patch_mp4.display().to_string(),
        ])
        .expect("patch mp4");

        let base_ch = [
            ch(1, 0, 2000, Some(500)),
            ch(2, 2000, 4000, Some(3000)),
            ch(3, 4000, 6000, Some(5000)),
        ];
        let patch_ch = [ch(2, 0, 4000, Some(1500))];
        let plan = planifier_epissure(&base_ch, &patch_ch).expect("plan");
        let (taille, sha) = epissoyer(&base_mp4, &patch_mp4, &plan, &out_mp4).expect("epissure");

        assert!(taille > 1000);
        assert_eq!(sha.len(), 64);
        let (w, h, dur_ms) = crate::hls::sonder(&out_mp4).expect("sonder");
        assert_eq!((w, h), (320, 180));
        // 2s + 4s + 2s = 8000 ms (tolérance d'encodage ±250 ms).
        assert!(
            (7750..=8250).contains(&dur_ms),
            "durée attendue ~8000 ms, obtenue {dur_ms} ms"
        );
        let _ = std::fs::remove_dir_all(&dir);
    }
}
