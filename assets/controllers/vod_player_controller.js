import { Controller } from '@hotwired/stimulus';
import { loadYouTubeApi } from '../youtube.js';

/*
 * Lecteur de la séance à la demande (YouTube en mode « verrouillé »).
 *
 * - Seule commande de lecture : pause / reprise (bouton ou clic sur l'image). Aucun
 *   contrôle YouTube : un calque transparent couvre la vidéo. Le volume et le plein
 *   écran restent proposés, comme pour le direct.
 * - Ni retour ni avance : le lecteur retient le point atteint (« reached »). Si la
 *   vidéo s'en écarte (touches média du clavier, écouteurs…), il y revient.
 * - La position est envoyée au serveur toutes les 15 s, à chaque pause et quand on
 *   quitte la page : un rechargement ou un autre appareil reprend au même point. Le
 *   serveur refuse tout retour en arrière et tout saut en avant.
 * - Ce même envoi vérifie que le billet a toujours la main et que les 24 h ne sont
 *   pas écoulées (heure du serveur, pas celle de l'appareil).
 * - Vue jusqu'au bout, la séance est finie.
 * - Filigrane et habillage publicitaire comme pour le direct ; les trois passages
 *   sont placés au quart, à la moitié et aux trois quarts de la vidéo.
 */

const SAVE_EVERY = 15_000;
const WATERMARK_EVERY = 12_000;
const CLOCK_EVERY = 500;
const PASSAGES = 3;
const MAX_AHEAD = 3; // avance tolérée, en secondes, au-delà du temps écoulé
const MAX_BACK = 5; // recul toléré : YouTube se recale sur une image clé voisine
const SEEK_EVERY = 5_000; // au plus un recalage par période : la vidéo doit avoir le temps de charger
const PLAY_ICON = 'M8 5v14l11-7z';
const PAUSE_ICON = 'M7 5h4v14H7zM13 5h4v14h-4z';

// États du lecteur YouTube
const ENDED = 0;
const PLAYING = 1;
const PAUSED = 2;

export default class extends Controller {
    static values = { fluxUrl: String, suiviUrl: String, csrf: String };
    static targets = [
        'stage', 'frame', 'shield', 'watermark', 'gate', 'status', 'join', 'hint', 'bar', 'pausedPanel',
        'playBtn', 'playIcon', 'time', 'muteBtn', 'waves', 'volume', 'fsBtn', 'usedPanel', 'endedPanel', 'remaining',
    ];

    connect() {
        this.stopped = false;
        this.joined = false;
        this.reached = 0; // secondes de vidéo atteintes
        this.observedAt = Date.now();
        this.lastSeek = 0;
        this.clockOffset = 0;
        this.expire = null; // millisecondes, heure du serveur ; null pour le supercode
        this.passageLength = 0;

        this.onContextMenu = (e) => e.preventDefault();
        this.stageTarget.addEventListener('contextmenu', this.onContextMenu);

        this.onFullscreenChange = () => this.stageTarget.classList.toggle('is-fullscreen', !!document.fullscreenElement);
        document.addEventListener('fullscreenchange', this.onFullscreenChange);
        if (!document.fullscreenEnabled) this.fsBtnTarget.hidden = true;

        // Onglet masqué ou page quittée : la position est gardée tout de suite
        this.onLeave = () => {
            if (document.visibilityState === 'hidden') this.save();
        };
        this.onPageHide = () => this.save();
        document.addEventListener('visibilitychange', this.onLeave);
        window.addEventListener('pagehide', this.onPageHide);

        this.onResize = () => this.moveWatermark();
        window.addEventListener('resize', this.onResize);

        this.moveTimer = setInterval(() => this.moveWatermark(), WATERMARK_EVERY);
        this.moveWatermark();
        this.clockTimer = setInterval(() => this.tick(), CLOCK_EVERY);

        this.prepare();
    }

    disconnect() {
        this.save();
        this.stopped = true;
        clearInterval(this.saveTimer);
        clearInterval(this.moveTimer);
        clearInterval(this.clockTimer);
        clearTimeout(this.hintTimer);
        this.stageTarget.removeEventListener('contextmenu', this.onContextMenu);
        document.removeEventListener('fullscreenchange', this.onFullscreenChange);
        document.removeEventListener('visibilitychange', this.onLeave);
        window.removeEventListener('pagehide', this.onPageHide);
        window.removeEventListener('resize', this.onResize);
        this.player?.destroy?.();
    }

    // --- Préparation : on récupère le flux et on crée le lecteur à l'arrêt -------

    async prepare() {
        try {
            const response = await this.post(this.fluxUrlValue);

            if (response.status === 409) return this.block('used');
            if (response.status === 410) return this.block('ended');
            if (response.status === 401 || response.status === 423) return location.reload();
            if (response.status === 503) return this.fail('La vidéo n\'est pas encore en ligne. Réessayez dans quelques minutes.');
            if (!response.ok) return this.fail('Impossible de charger la séance. Rechargez la page.');

            const { videoId, ...etat } = await response.json();
            this.reached = etat.position;
            this.sync(etat);
            if (this.stopped) return;
            // La position n'est envoyée qu'une fois connue celle du serveur
            this.saveTimer = setInterval(() => this.save(), SAVE_EVERY);

            await loadYouTubeApi();
            if (this.stopped) return;

            this.player = new YT.Player(this.frameTarget, {
                videoId,
                playerVars: {
                    autoplay: 0,
                    controls: 0,
                    disablekb: 1,
                    fs: 0,
                    rel: 0,
                    iv_load_policy: 3,
                    modestbranding: 1,
                    playsinline: 1,
                    start: Math.floor(this.reached),
                    origin: location.origin,
                },
                events: {
                    onReady: () => {
                        this.statusTarget.textContent = this.reached > 0 ? `Vous en étiez à ${this.clockText(this.reached)}.` : 'Votre séance est prête.';
                        this.joinTarget.disabled = false;
                    },
                    onStateChange: (e) => this.onState(e.data),
                    onError: () => (this.hintTarget.hidden = false),
                },
            });
        } catch (e) {
            this.fail('Connexion impossible. Vérifiez votre réseau et rechargez la page.');
        }
    }

    fail(message) {
        this.statusTarget.textContent = message;
        this.joinTarget.hidden = true;
    }

    // --- Actions ---------------------------------------------------------------

    // Appelé par un clic : le son peut alors démarrer
    join() {
        if (!this.player) return;
        this.player.unMute();
        this.player.setVolume(Number(this.volumeTarget.value));

        this.gateTarget.hidden = true;
        this.barTarget.hidden = false;
        this.syncMuteIcon();

        this.joined = true;
        this.seek(this.reached);
        this.play();
    }

    // La seule commande de lecture
    toggle() {
        if (!this.player || !this.joined) return;
        if (this.player.getPlayerState() === PLAYING) this.player.pauseVideo();
        else this.play();
    }

    retry() {
        this.player?.unMute();
        this.play();
    }

    play() {
        if (!this.player) return;
        this.hintTarget.hidden = true;
        clearTimeout(this.hintTimer);
        this.player.playVideo();

        // Si rien ne démarre (navigateur strict, connexion très lente…)
        this.hintTimer = setTimeout(() => {
            if (this.player && ![PLAYING, 3].includes(this.player.getPlayerState())) this.hintTarget.hidden = false;
        }, 5000);
    }

    toggleMute() {
        if (!this.player) return;
        if (this.player.isMuted() || this.player.getVolume() === 0) {
            this.player.unMute();
            if (this.player.getVolume() === 0) {
                this.player.setVolume(60);
                this.volumeTarget.value = 60;
            }
        } else {
            this.player.mute();
        }
        this.syncMuteIcon();
    }

    setVolume() {
        if (!this.player) return;
        const volume = Number(this.volumeTarget.value);
        this.player.setVolume(volume);
        volume === 0 ? this.player.mute() : this.player.unMute();
        this.syncMuteIcon();
    }

    toggleFullscreen() {
        if (document.fullscreenElement) document.exitFullscreen?.();
        else this.stageTarget.requestFullscreen?.().catch(() => {});
    }

    syncMuteIcon() {
        const muted = !this.player || this.player.isMuted() || Number(this.volumeTarget.value) === 0;
        this.wavesTarget.style.display = muted ? 'none' : '';
        this.muteBtnTarget.setAttribute('aria-label', muted ? 'Activer le son' : 'Couper le son');
    }

    // --- État du lecteur -------------------------------------------------------

    onState(state) {
        if (this.stopped || !this.joined) return;

        if (state === ENDED) {
            // Fin annoncée au serveur : la séance ne pourra pas être revue
            this.save(true);
            this.block('ended');
            return;
        }
        if (state === PLAYING) {
            clearTimeout(this.hintTimer);
            this.hintTarget.hidden = true;
            this.showPaused(false);
        }
        if (state === PAUSED) {
            this.showPaused(true);
            this.save();
        }
    }

    showPaused(paused) {
        this.pausedPanelTarget.hidden = !paused;
        this.playIconTarget.setAttribute('d', paused ? PLAY_ICON : PAUSE_ICON);
        this.playBtnTarget.setAttribute('aria-label', paused ? 'Reprendre la lecture' : 'Mettre en pause');
    }

    // --- Position : ni retour ni avance ----------------------------------------

    tick() {
        if (this.stopped) return;
        if (this.expire !== null && this.now() >= this.expire) return this.block('ended');

        this.follow();
        this.updateHabillage();
        this.updateTexts();
    }

    follow() {
        const now = Date.now();
        const elapsed = (now - this.observedAt) / 1000; // les minuteries peuvent prendre du retard
        this.observedAt = now;

        if (!this.joined || !this.player || this.player.getPlayerState() !== PLAYING) return;

        const current = this.player.getCurrentTime();
        if (current > this.reached + elapsed + MAX_AHEAD || current < this.reached - MAX_BACK) {
            if (now - this.lastSeek > SEEK_EVERY) this.seek(this.reached);
            return;
        }
        this.reached = Math.max(this.reached, current);
    }

    seek(position) {
        this.lastSeek = Date.now();
        this.player.seekTo(position, true);
    }

    // --- Suivi par le serveur --------------------------------------------------

    async save(ended = false) {
        if (this.stopped || !this.saveTimer) return;

        const body = new URLSearchParams({ position: String(Math.floor(this.reached)) });
        if (ended) body.set('fin', '1');

        try {
            // keepalive : l'envoi aboutit même si la page est fermée dans la foulée
            const response = await this.post(this.suiviUrlValue, { body, keepalive: true });
            if (response.status === 409) this.block('used');
            else if (response.status === 410) this.block('ended');
            else if (response.status === 401 || response.status === 423) location.reload(); // déconnecté ou accès fermé
            else if (response.ok) this.sync(await response.json());
        } catch (e) {
            // réseau coupé un instant : on réessaie au prochain envoi
        }
    }

    sync({ maintenant, expire, passage }) {
        if (this.stopped) return;
        this.clockOffset = maintenant - Date.now();
        this.expire = expire;
        this.passageLength = passage;
        this.tick();
    }

    now() {
        return Date.now() + this.clockOffset;
    }

    post(url, options = {}) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': this.csrfValue, Accept: 'application/json' },
            ...options,
        });
    }

    // La vidéo est retirée de la page, puis un panneau explique pourquoi
    block(reason) {
        if (this.stopped) return;
        this.stopped = true;
        clearInterval(this.saveTimer);
        clearInterval(this.clockTimer);
        clearTimeout(this.hintTimer);
        this.stageTarget.classList.remove('has-habillage');

        if (document.fullscreenElement) document.exitFullscreen?.();
        this.player?.destroy?.();
        this.player = null;

        [this.shieldTarget, this.gateTarget, this.hintTarget, this.barTarget, this.pausedPanelTarget]
            .forEach((el) => (el.hidden = true));
        if (this.hasWatermarkTarget) this.watermarkTarget.hidden = true;
        this.stageTarget.querySelectorAll('iframe, .live__frame').forEach((el) => el.remove());

        ({ used: this.usedPanelTarget, ended: this.endedPanelTarget })[reason].hidden = false;
    }

    // --- Affichage -------------------------------------------------------------

    // « 1:02:09 » ou « 12:05 »
    clockText(seconds) {
        const s = Math.floor(seconds);
        const two = (n) => String(n).padStart(2, '0');
        const [h, m] = [Math.floor(s / 3600), Math.floor((s % 3600) / 60)];
        return h ? `${h}:${two(m)}:${two(s % 60)}` : `${m}:${two(s % 60)}`;
    }

    updateTexts() {
        const total = this.player?.getDuration?.() || 0; // 0 tant que YouTube ne l'a pas chargée
        this.timeTarget.textContent = total ? `${this.clockText(this.reached)} / ${this.clockText(total)}` : this.clockText(this.reached);

        if (this.hasRemainingTarget && this.expire !== null) {
            const minutes = Math.max(0, Math.ceil((this.expire - this.now()) / 60_000));
            const text = minutes >= 60 ? `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}` : `${minutes} min`;
            this.remainingTarget.textContent = `, soit encore ${text}`;
        }
    }

    // --- Habillage publicitaire ------------------------------------------------

    // Placé selon la position dans la vidéo : une pause suspend aussi le passage
    updateHabillage() {
        const total = this.player?.getDuration?.() || 0;
        let active = false;

        if (this.joined && total && this.passageLength) {
            const gap = total / (PASSAGES + 1);
            const length = Math.min(this.passageLength / 1000, gap / 2);
            active = Array.from({ length: PASSAGES }, (_, i) => (i + 1) * gap)
                .some((start) => this.reached >= start && this.reached < start + length);
        }
        this.stageTarget.classList.toggle('has-habillage', active);
    }

    // --- Filigrane -------------------------------------------------------------

    moveWatermark() {
        if (!this.hasWatermarkTarget) return; // filigrane désactivé dans l'administration
        const mark = this.watermarkTarget;
        const box = mark.parentElement;
        // Plus grande position, en %, où le code tient encore en entier
        const free = (total, size) => (total ? Math.max(0, 100 - (size / total) * 100) : 0);
        const between = (min, max) => (max > min ? min + Math.random() * (max - min) : Math.max(0, max / 2));
        // en bas, on laisse la place des commandes
        mark.style.top = `${between(5, free(box.clientHeight, mark.offsetHeight) - 18)}%`;
        mark.style.left = `${between(3, free(box.clientWidth, mark.offsetWidth) - 3)}%`;
    }
}
