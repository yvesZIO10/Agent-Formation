//! Les sous-titres incrustés (retouches du 23/11) : les phrases de la voix off, chacune le temps de sa part de la
//! piste, dessinées par libass au style que le créateur a choisi. Même découpage que les sous-titres du lecteur
//! (MediaPlayback::spoken côté plateforme).
use serde_json::Value;

/// Le style, sur une image de 1080 de haut ; libass l'adapte à la taille de la vidéo.
#[derive(Debug, Clone, PartialEq)]
pub struct Style {
    pub taille: u32,
    /// `#rrggbb`.
    pub couleur: String,
    /// `none`, `dark` ou `light` : ce qu'il y a derrière le texte.
    pub plaque: String,
    pub en_haut: bool,
}

impl Style {
    /// Le style que la plateforme envoie ; rien de lisible, rien d'incrusté.
    pub fn lire(v: &Value) -> Option<Self> {
        let couleur = v["color"].as_str().filter(|c| {
            c.len() == 7 && c.starts_with('#') && c[1..].bytes().all(|o| o.is_ascii_hexdigit())
        })?;
        Some(Self {
            taille: v["size_px"].as_u64()?.clamp(24, 96) as u32,
            couleur: couleur.to_ascii_uppercase(),
            plaque: match v["plate"].as_str() {
                Some(p @ ("dark" | "light")) => p.into(),
                _ => "none".into(),
            },
            en_haut: v["position"] == "top",
        })
    }
}

/// Les phrases d'une piste, chacune sa part de la durée selon sa longueur.
pub fn phrases(texte: &str, debut: u64, duree: u64) -> Vec<(u64, u64, String)> {
    let mut morceaux = Vec::new();
    let mut courant = String::new();
    let mut fin_de_phrase = false;
    for c in texte.chars() {
        if fin_de_phrase && c.is_whitespace() {
            morceaux.push(std::mem::take(&mut courant));
            fin_de_phrase = false;
            continue;
        }
        fin_de_phrase = matches!(c, '.' | '!' | '?' | '…');
        courant.push(c);
    }
    morceaux.push(courant);
    let morceaux: Vec<String> = morceaux
        .into_iter()
        .map(|m| m.trim().to_string())
        .filter(|m| !m.is_empty())
        .collect();
    let total: usize = morceaux
        .iter()
        .map(|m| m.chars().count())
        .sum::<usize>()
        .max(1);
    let mut t = debut;
    morceaux
        .into_iter()
        .map(|m| {
            let longueur = (duree as f64 * m.chars().count() as f64 / total as f64).round() as u64;
            let cue = (t, t + longueur, m);
            t += longueur;
            cue
        })
        .collect()
}

/// `#RRGGBB` et une opacité 0–255 en couleur ASS : &HAABBGGRR, AA étant la transparence.
fn ass_couleur(hex: &str, opacite: u8) -> String {
    format!(
        "&H{:02X}{}{}{}",
        255 - opacite,
        &hex[5..7],
        &hex[3..5],
        &hex[1..3]
    )
}

fn temps(ms: u64) -> String {
    let cs = ms / 10;
    format!(
        "{}:{:02}:{:02}.{:02}",
        cs / 360_000,
        cs / 6000 % 60,
        cs / 100 % 60,
        cs % 100
    )
}

/// Le fichier ASS : un style, une ligne par phrase. Le texte ne peut pas ouvrir de balise ASS.
pub fn ass(cues: &[(u64, u64, String)], style: &Style) -> String {
    let (bord, contour, ombre, plaque) = match style.plaque.as_str() {
        "dark" => (3, 12, 0, ass_couleur("#000000", 166)),
        "light" => (3, 12, 0, ass_couleur("#FFFFFF", 217)),
        _ => (1, 3, 1, ass_couleur("#000000", 200)),
    };
    let (alignement, marge) = if style.en_haut { (8, 60) } else { (2, 70) };
    let mut f = format!(
        "[Script Info]\nScriptType: v4.00+\nPlayResX: 1920\nPlayResY: 1080\nWrapStyle: 0\nScaledBorderAndShadow: yes\n\n\
         [V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, \
         ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n\
         Style: Voix,Inter,{taille},{texte},{texte},{plaque},{plaque},-1,0,0,0,100,100,0,0,{bord},{contour},{ombre},{alignement},160,160,{marge},1\n\n\
         [Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n",
        taille = style.taille,
        texte = ass_couleur(&style.couleur, 255),
    );
    for (debut, fin, texte) in cues.iter().filter(|(d, f, _)| f > d) {
        let sur: String = texte
            .chars()
            .map(|c| match c {
                '{' => '(',
                '}' => ')',
                '\\' => '/',
                '\n' | '\r' => ' ',
                c => c,
            })
            .collect();
        f.push_str(&format!(
            "Dialogue: 0,{},{},Voix,,0,0,0,,{sur}\n",
            temps(*debut),
            temps(*fin)
        ));
    }
    f
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn chaque_phrase_a_sa_part_de_la_piste() {
        let p = phrases("Cliquez ici. Puis là !", 1000, 2000);
        assert_eq!(p.len(), 2);
        assert_eq!((p[0].0, p[0].2.as_str()), (1000, "Cliquez ici."));
        assert_eq!(p[1].1, 3000, "la dernière phrase finit avec la piste");
    }

    #[test]
    fn le_texte_n_ouvre_aucune_balise_et_le_style_suit_le_choix() {
        let style = Style::lire(
            &json!({"size_px": 44, "color": "#ffcc00", "plate": "dark", "position": "top"}),
        )
        .unwrap();
        let f = ass(&[(0, 1500, "Tapez {\\b1}gras".into())], &style);
        assert!(f.contains("Style: Voix,Inter,44,&H0000CCFF,"), "{f}");
        assert!(f.contains(",3,12,0,8,"), "plaque sombre, en haut : {f}");
        assert!(f.contains("Dialogue: 0,0:00:00.00,0:00:01.50,Voix,,0,0,0,,Tapez (/b1)gras"));
    }

    #[test]
    fn un_style_illisible_n_incruste_rien() {
        assert!(Style::lire(&json!({"size_px": 44, "color": "jaune"})).is_none());
        assert!(Style::lire(&Value::Null).is_none());
    }
}
