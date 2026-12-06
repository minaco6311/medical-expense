/*
 * 領収書の背面カメラ撮影。
 * - <input capture="environment"> は端末・ブラウザによって写真ライブラリが開くことがあるため、
 *   対応環境では getUserMedia で背面カメラを直接起動し、ページ内で撮影・撮り直し・キャンセルできるようにする。
 * - 撮影した JPEG は既存の images[] の input（#camera）に入れ、従来どおりのフォーム送信・OCR・保存に渡す。
 * - 画像はサーバーへ送信するまで端末内だけで扱い、カメラは閉じたとき・画面を離れたときに必ず停止する。
 * - getUserMedia を使えない環境、または利用者が拒否した場合は、端末のカメラアプリを開く input に切り替える。
 */
const JPEG_QUALITY = 0.95;
const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

const supportsDirectCamera = () => window.isSecureContext
    && typeof navigator.mediaDevices?.getUserMedia === 'function'
    && typeof HTMLDialogElement === 'function'
    && (() => {
        try {
            return new DataTransfer().items !== undefined;
        } catch {
            return false;
        }
    })();

const cameraErrorMessage = (error) => {
    switch (error?.name) {
    case 'NotAllowedError':
    case 'SecurityError':
        return 'カメラの使用が許可されていません。ブラウザやOSの設定でこのサイトのカメラを許可するか、「端末のカメラアプリで撮影」を使ってください。';
    case 'NotFoundError':
    case 'OverconstrainedError':
        return 'カメラが見つかりませんでした。「端末のカメラアプリで撮影」か、写真ライブラリから選んでください。';
    case 'NotReadableError':
    case 'AbortError':
        return 'カメラを起動できませんでした。他のアプリがカメラを使っていないか確認してから、もう一度お試しください。';
    default:
        return 'カメラを起動できませんでした。「端末のカメラアプリで撮影」か、写真ライブラリから選んでください。';
    }
};

// 高画素のセンサーでもサーバーの上限（画素数・容量）に収まるよう、長辺 MAX_EDGE に縮める。
const MAX_EDGE = 4096;
const MAX_BYTES = 8 * 1024 * 1024;
async function fitForUpload(blob) {
    const bitmap = await createImageBitmap(blob);
    const longEdge = Math.max(bitmap.width, bitmap.height);
    if (longEdge <= MAX_EDGE && blob.size <= MAX_BYTES) {
        bitmap.close();
        return blob;
    }
    const scale = Math.min(1, MAX_EDGE / longEdge);
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
}

function setupReceiptCamera(root) {
    const input = root.querySelector('#camera');
    const dialog = root.querySelector('[data-camera-dialog]');
    const video = root.querySelector('[data-camera-video]');
    const still = root.querySelector('[data-camera-still]');
    const status = root.querySelector('[data-camera-status]');
    const openButton = root.querySelector('[data-camera-open]');
    const openLabel = root.querySelector('[data-camera-open-label]');
    const summary = root.querySelector('[data-camera-summary]');
    const clearButton = root.querySelector('[data-camera-clear]');
    const shoot = root.querySelector('[data-camera-shoot]');
    const retake = root.querySelector('[data-camera-retake]');
    const use = root.querySelector('[data-camera-use]');
    const fallback = root.querySelector('[data-camera-fallback]');
    const cancel = root.querySelector('[data-camera-cancel]');
    const batchMax = Number(root.dataset.batchMax) || 10;

    let stream = null;
    let starting = null;
    let shot = null;
    let shotUrl = null;
    const captured = [];

    const setState = (state) => {
        root.dataset.cameraState = state;
    };

    const stopStream = () => {
        if (stream) {
            stream.getTracks().forEach((track) => track.stop());
        }
        stream = null;
        video.pause();
        video.srcObject = null;
        shoot.disabled = true;
    };

    const discardShot = () => {
        if (shotUrl) {
            URL.revokeObjectURL(shotUrl);
        }
        shot = null;
        shotUrl = null;
        still.removeAttribute('src');
        still.hidden = true;
    };

    const showLive = () => {
        video.hidden = false;
        shoot.hidden = false;
        retake.hidden = true;
        use.hidden = true;
    };

    const syncInput = () => {
        const transfer = new DataTransfer();
        captured.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
        summary.hidden = captured.length === 0;
        clearButton.hidden = captured.length === 0;
        summary.textContent = captured.length === 0
            ? ''
            : `撮影済み ${captured.length}枚。「取り込んで読み取る」で送信します。続けて撮影することもできます。`;
        openLabel.textContent = captured.length === 0 ? '背面カメラを起動' : '続けて撮影する';
        openButton.disabled = captured.length >= batchMax;
    };

    const startStream = async () => {
        if (stream || starting) {
            return starting;
        }
        setState('starting');
        status.textContent = 'カメラを起動しています…';
        fallback.hidden = true;
        starting = (async () => {
            try {
                const media = await navigator.mediaDevices.getUserMedia({
                    audio: false,
                    video: {
                        facingMode: { ideal: 'environment' },
                        // 領収書は縦長の紙なので、写真と同じ 4:3 で最大解像度を求める（文字の読み取り精度のため）。
                        width: { ideal: 4032 },
                        height: { ideal: 3024 },
                        aspectRatio: { ideal: 4 / 3 },
                    },
                });
                if (!dialog.open || document.visibilityState === 'hidden') {
                    media.getTracks().forEach((track) => track.stop());
                    return;
                }
                stream = media;
                video.srcObject = media;
                await video.play().catch(() => {});
                shoot.disabled = false;
                status.textContent = '領収書全体が枠に収まるようにして「撮影する」を押してください。';
                setState('live');
            } catch (error) {
                stopStream();
                status.textContent = cameraErrorMessage(error);
                fallback.hidden = false;
                setState('error');
            } finally {
                starting = null;
            }
        })();

        return starting;
    };

    const closeCamera = () => {
        stopStream();
        discardShot();
        showLive();
        status.textContent = '';
        setState('stopped');
        if (dialog.open) {
            dialog.close();
        }
    };

    openButton.addEventListener('click', () => {
        if (captured.length >= batchMax) {
            return;
        }
        discardShot();
        showLive();
        dialog.showModal();
        void startStream();
    });

    const showShot = (blob) => {
        discardShot();
        shot = blob;
        shotUrl = URL.createObjectURL(blob);
        still.src = shotUrl;
        still.hidden = false;
        video.hidden = true;
        shoot.hidden = true;
        retake.hidden = false;
        use.hidden = false;
        status.textContent = '文字が読めるか確認し、「この写真を使う」か「撮り直す」を選んでください。';
        setState('captured');
        // 確認中はカメラを止める（撮り直すときに再開する）。
        stopStream();
    };

    const frameBlob = () => new Promise((resolve) => {
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY);
    });

    // 対応環境（Android の Chrome など）では、映像のフレームではなくセンサーの静止画で撮る。
    const stillPhoto = async () => {
        const track = stream?.getVideoTracks()[0];
        if (typeof window.ImageCapture !== 'function' || !track) {
            return null;
        }
        try {
            const blob = await new window.ImageCapture(track).takePhoto();
            return blob && PHOTO_TYPES.includes(blob.type) && blob.size > 0 ? await fitForUpload(blob) : null;
        } catch {
            return null;
        }
    };

    shoot.addEventListener('click', async () => {
        if (!stream || video.videoWidth === 0) {
            return;
        }
        shoot.disabled = true;
        status.textContent = '撮影しています…';
        const blob = (await stillPhoto()) ?? (stream ? await frameBlob() : null);
        if (!blob) {
            status.textContent = '撮影できませんでした。もう一度お試しください。';
            shoot.disabled = !stream;
            return;
        }
        showShot(blob);
    });

    retake.addEventListener('click', () => {
        discardShot();
        showLive();
        void startStream();
    });

    use.addEventListener('click', () => {
        if (!shot) {
            return;
        }
        const stamp = new Date().toISOString().replace(/[^0-9]/g, '').slice(0, 14);
        const extension = { 'image/png': 'png', 'image/webp': 'webp' }[shot.type] ?? 'jpg';
        captured.push(new File([shot], `camera-${stamp}-${captured.length + 1}.${extension}`, { type: shot.type || 'image/jpeg' }));
        syncInput();
        closeCamera();
        openButton.focus();
    });

    fallback.addEventListener('click', () => {
        closeCamera();
        // 端末のカメラアプリで撮った写真は input の change で受け取る。
        input.click();
    });

    cancel.addEventListener('click', closeCamera);
    // Esc キーや戻る操作でダイアログが閉じられた場合もカメラを止める。
    dialog.addEventListener('cancel', closeCamera);
    dialog.addEventListener('close', () => {
        stopStream();
        discardShot();
    });

    clearButton.addEventListener('click', () => {
        captured.length = 0;
        syncInput();
    });

    input.addEventListener('change', () => {
        // 端末のカメラアプリで撮影した写真は、それまでに撮影した分に追加する。
        const added = Array.from(input.files).filter((file) => !captured.includes(file));
        captured.push(...added.slice(0, Math.max(0, batchMax - captured.length)));
        syncInput();
    });

    // 画面を離れる・アプリを切り替えるときはカメラを止め、戻ったら確認中でなければ再開する。
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            stopStream();
        } else if (dialog.open && !shot) {
            void startStream();
        }
    });
    window.addEventListener('pagehide', closeCamera);

    root.querySelector('[data-camera-native]').hidden = true;
    root.querySelector('[data-camera-enhanced]').hidden = false;
    openButton.hidden = false;
    setState('ready');
}

document.querySelectorAll('[data-receipt-camera]').forEach((root) => {
    if (supportsDirectCamera()) {
        setupReceiptCamera(root);
    } else {
        root.dataset.cameraState = 'native';
    }
});
