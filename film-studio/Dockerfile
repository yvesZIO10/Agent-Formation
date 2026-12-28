# Atelier de films : un agent sans écran + la bibliothèque Lemo-Opuscar, telle quelle.
# Même moteur d'agent, même skill, mêmes guides, mêmes outils que sur un poste : un brief entre, un film sort.
# Les images sont demandées à la plateforme. Une entrée de rendu limite le parallélisme selon la mémoire.
# Les consignes du réalisateur vivent dans SANS-ECRAN.md.
FROM node:22-trixie-slim

# La version de la bibliothèque est figée : la changer se fait ici, par une PR.
ARG LEMO_REF=439b98af08b04400f8fd8a8dd19cd773c0c96532

# ffmpeg 7 et Python 3.13 viennent de Debian 13 (la bibliothèque demande ffmpeg 7+ et Python 3.11 à 3.13).
RUN apt-get update && apt-get install -y --no-install-recommends \
        git ca-certificates curl ffmpeg python3 python3-venv dumb-init \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --shell /bin/sh studio

ENV LEMO_OPUSCAR_HOME=/opt/lemo-opuscar
WORKDIR /opt/lemo-opuscar
RUN git init --quiet . \
    && git fetch --quiet --depth 1 https://github.com/lemomo-ai/lemo-opuscar.git "$LEMO_REF" \
    && git checkout --quiet FETCH_HEAD \
    && npm install --no-audit --no-fund --loglevel=error \
    && node node_modules/playwright-core/cli.js install-deps chromium-headless-shell \
    && rm -rf /var/lib/apt/lists/* \
    && chown -R studio:studio /opt/lemo-opuscar

# Tout est embarqué à la construction (paquets, voix, instruments, HDRI) : un film ne télécharge
# plus rien de la bibliothèque pendant qu'il se fabrique.
USER studio
RUN sh plugin/skills/lemo-opuscar/scripts/setup.sh deps voice music
RUN sh tools/fetch.sh hdri && sh tools/fetch.sh instruments all

# The voice of a film is checked by speech recognition. The library fetches a model the first time it asks for one:
# measured on 03/12, that was 12 of the 28 minutes of a 15-second film. The three it uses are fetched here, once.
RUN .venv/bin/python -c "from faster_whisper import WhisperModel; [WhisperModel(m, device='cpu', compute_type='int8') for m in ('base', 'small', 'medium')]"

# L'agent : le moteur de Claude Code pris comme bibliothèque (SDK d'agent), version figée par le verrou npm.
USER root
WORKDIR /opt/film-studio
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund --loglevel=error
COPY SANS-ECRAN.md produire.mjs atelier.mjs lanceur.mjs livraison.mjs couleurs.mjs concurrence.mjs cout.mjs ./
# Preserve the original renderer beside the entry point that enforces the runtime memory budget.
RUN cp /opt/lemo-opuscar/core/render/video.mjs /opt/lemo-opuscar/core/render/video.lemo.mjs
COPY entree-rendu.mjs /opt/lemo-opuscar/core/render/video.mjs
COPY --chown=studio:studio gen_image.py /opt/lemo-opuscar/core/image/gen_image.py
RUN mkdir /job /data && chown studio:studio /job

# Un rendu complet dure plusieurs minutes : les délais par défaut du mode sans écran le couperaient.
ENV DISABLE_AUTOUPDATER=1     CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1     BASH_DEFAULT_TIMEOUT_MS=1800000     BASH_MAX_TIMEOUT_MS=3600000     CLAUDE_CODE_PRINT_BG_WAIT_CEILING_MS=0
WORKDIR /job
# Par défaut, le lanceur : il allume un facteur (atelier.mjs) par film. Le facteur, en root, lance le réalisateur sous `studio`, sans le jeton de la plateforme.
# Un seul film à la main : docker run --user studio -v <dossier>:/job ... node /opt/film-studio/produire.mjs
ENTRYPOINT ["/usr/bin/dumb-init", "--"]
CMD ["node", "/opt/film-studio/lanceur.mjs"]
