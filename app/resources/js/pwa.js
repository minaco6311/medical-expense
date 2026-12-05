if (window.isSecureContext && 'serviceWorker' in navigator) {
    navigator.serviceWorker.register('/service-worker.js', { scope: '/' }).catch(() => {});
}

const privatePage = document.querySelector('meta[name="auth-state"]')?.content === '1';
const guardDocument = () => {
    document.documentElement.style.visibility = 'hidden';
};

if (privatePage) {
    window.addEventListener('pagehide', guardDocument);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.location.reload();
        }
    });

    // 別のタブでログアウトしたときも、現在のセッションで画面を取り直す。
    window.addEventListener('storage', (event) => {
        if (event.key === 'medical-expense-session-ended') {
            guardDocument();
            window.location.reload();
        }
    });
} else if (document.querySelector('meta[name="session-ended"]')) {
    try {
        localStorage.setItem('medical-expense-session-ended', crypto.randomUUID());
    } catch {
        // ストレージを利用できない場合も、戻る・進む操作では再読み込みする。
    }
}
