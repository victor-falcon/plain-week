/** The installable app: update and offline toasts, the install card, feedback. */
export const pwa = {
    'pwa.offlineVisit': "You're offline. This page needs a connection.",
    'pwa.updateAvailable': 'Update available',
    'pwa.reload': 'Reload',
    'pwa.sendFeedback': 'Send feedback',
    'pwa.installMobileApp': 'Install mobile app',
    'pwa.installTitle': 'Plain Week on your phone',
    'pwa.installDescriptionSignedIn':
        'Get the app, or install it from the browser: either way it works offline. Log in there to see the same week.',
    'pwa.installDescriptionGuest':
        'Get the app, or install it from the browser: either way it works offline. Without an account, your phone keeps its own planner.',
    /** Under the store buttons on a self-hosted instance: the apps connect to plainweek.eu unless told otherwise. */
    'pwa.selfHostedServer':
        'At sign-in in the app, choose your own server and enter <host>{host}</host>.',
    'pwa.fromBrowser': 'Or install it from the browser',
    'pwa.qrLabel': 'QR code for {value}',
    'pwa.scanCode':
        "Scan the code with your phone's camera, or open <host>{host}</host> in its browser.",
    'pwa.iphone': 'iPhone',
    'pwa.android': 'Android',
    'pwa.iphoneOpenSafari': 'Open it in Safari.',
    'pwa.iphoneShare': 'Tap Share <shareIcon></shareIcon>.',
    'pwa.iphoneAddToHome':
        'Choose <action>Add to Home Screen</action> <addIcon></addIcon>, then Add.',
    'pwa.androidOpenChrome': 'Open it in Chrome.',
    'pwa.androidMenu': 'Tap the menu <menuIcon></menuIcon>.',
    'pwa.androidInstall':
        'Choose <action>Install app</action> (or Add to Home screen), then Install.',
    'pwa.gotIt': 'Got it',
} as const;
