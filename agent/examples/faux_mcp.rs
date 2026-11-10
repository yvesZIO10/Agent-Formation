//! Faux `openscreen mcp` pour les tests : `faux_mcp <journal> <ok|refus|muet> mcp`.
//! `muet` : le premier `stopRecording` du journal ne répond jamais, comme à l'étape 2.
//! JSON-RPC ligne à ligne sur stdin et stdout, avec les réponses du vrai serveur (`electron/mcp/media-tools.ts`).
use std::fs::{self, OpenOptions};
use std::io::{BufRead, Write, stdin, stdout};
use std::thread;
use std::time::Duration;

use serde_json::{Value, json};

fn texte(contenu: &str, erreur: bool) -> Value {
    json!({"content": [{"type": "text", "text": contenu}], "isError": erreur})
}

fn outil(nom: &str, args: &Value, mode: &str) -> Value {
    match (nom, mode) {
        ("startRecording", "ok") => texte("{\"recording\":true,\"startedAt\":1000}\nRecording. Drive the app now.", false),
        ("startRecording", _) => texte("The recording did not start: No window title contains x", true),
        ("stopRecording", _) => texte(
            &json!({"projectId": "projet", "checkpointId": "c", "videoPath": "C:/absent/prise.mp4", "durationSec": 30.0,
                    "recordingStartedAt": 1000, "autoZooms": 2})
            .to_string(),
            false,
        ),
        ("setPointerTrack", _) => texte(r#"{"samples":2,"autoZoomsAdded":1}"#, false),
        ("addTrims", "ok") => texte(r#"{"requested":1,"appliedCount":1,"refusedCount":0,"applied":[]}"#, false),
        ("addTrims", _) => texte(r#"{"requested":1,"appliedCount":0,"refusedCount":1,"refused":[]}"#, false),
        ("exportVideo", "ok") => {
            fs::write(args["path"].as_str().unwrap(), b"video").unwrap();
            texte(r#"{"path":"x","format":"mp4","width":1920,"height":1080}"#, false)
        }
        ("exportVideo", _) => texte("The export failed: non", true),
        _ => texte("{}", false),
    }
}

fn main() {
    let args: Vec<String> = std::env::args().collect();
    let (chemin, mode) = (&args[1], &args[2]);
    assert_eq!(args[3], "mcp");
    for ligne in stdin().lock().lines() {
        let Ok(ligne) = ligne else { return };
        let m: Value = serde_json::from_str(&ligne).unwrap();
        let resultat = match m["method"].as_str() {
            Some("initialize") => json!({
                "protocolVersion": m["params"]["protocolVersion"],
                "capabilities": {"tools": {}},
                "serverInfo": {"name": "faux", "version": "1"},
            }),
            Some("tools/call") => {
                let (nom, arguments) = (m["params"]["name"].as_str().unwrap(), &m["params"]["arguments"]);
                let trace = json!({"pid": std::process::id(), "outil": nom, "args": arguments});
                let mut journal = OpenOptions::new().create(true).append(true).open(chemin).unwrap();
                writeln!(journal, "{trace}").unwrap();
                let deja = fs::read_to_string(chemin).unwrap().matches("stopRecording").count();
                if nom == "stopRecording" && mode == "muet" && deja == 1 {
                    thread::sleep(Duration::from_secs(3600));
                }
                outil(nom, arguments, if mode == "muet" { "ok" } else { mode })
            }
            _ => continue,
        };
        let reponse = json!({"jsonrpc": "2.0", "id": m["id"], "result": resultat});
        let mut sortie = stdout().lock();
        writeln!(sortie, "{reponse}").unwrap();
        sortie.flush().unwrap();
    }
}
