/* Chargement unique de l'API du lecteur YouTube, partagée par le direct et la séance à la demande. */
let youtubeApi = null;

export function loadYouTubeApi() {
    if (window.YT?.Player) return Promise.resolve();
    if (youtubeApi) return youtubeApi;

    youtubeApi = new Promise((resolve) => {
        const previous = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = () => {
            previous?.();
            resolve();
        };
        const script = document.createElement('script');
        script.src = 'https://www.youtube.com/iframe_api';
        document.head.appendChild(script);
    });

    return youtubeApi;
}
