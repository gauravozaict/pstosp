<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Terms of Service - {{ config('app.name') }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 800px; margin: 0 auto; padding: 2rem; line-height: 1.6; color: #333; }
        h1 { color: #1a1a1a; border-bottom: 2px solid #eee; padding-bottom: .5rem; }
        h2 { color: #2c2c2c; margin-top: 2rem; }
        p, li { color: #555; }
        footer { margin-top: 3rem; padding-top: 1rem; border-top: 1px solid #eee; font-size: .875rem; color: #888; }
    </style>
</head>
<body>
    <h1>Terms of Service</h1>
    <p><strong>Last updated:</strong> {{ date('F j, Y') }}</p>

    <p>These Terms of Service ("Terms") govern your use of {{ config('app.name') }} (the "App"). By installing and using the App, you agree to these Terms.</p>

    <h2>1. Service Description</h2>
    <p>{{ config('app.name') }} is a data migration tool that transfers products, customers, orders, and URL redirects from PrestaShop to Shopify. The App processes data through the official APIs of both platforms.</p>

    <h2>2. User Responsibilities</h2>
    <ul>
        <li>You must have the legal authority to migrate the data.</li>
        <li>You are responsible for maintaining the security of your PrestaShop and Shopify accounts.</li>
        <li>You agree not to use the App for any unlawful purpose.</li>
        <li>You should review migrated data for accuracy after migration.</li>
    </ul>

    <h2>3. Data Handling</h2>
    <p>We process your store data solely for the purpose of migration. All data is transmitted securely over HTTPS. Credentials are encrypted at rest. See our <a href="/privacy">Privacy Policy</a> for details.</p>

    <h2>4. Limitation of Liability</h2>
    <p>The App is provided "as is" without warranty of any kind. We are not liable for any data loss, corruption, or damages arising from the use of the App. You should always maintain backups of your data before migration.</p>

    <h2>5. Termination</h2>
    <p>You may uninstall the App at any time. Upon uninstallation, we will delete your data in accordance with our Privacy Policy. We reserve the right to terminate access for violation of these Terms.</p>

    <h2>6. Changes to Terms</h2>
    <p>We may update these Terms from time to time. Continued use of the App after changes constitutes acceptance of the new Terms.</p>

    <h2>7. Contact</h2>
    <p>For questions about these Terms, contact us at <a href="mailto:{{ config('shopify.support_email', 'support@example.com') }}">{{ config('shopify.support_email', 'support@example.com') }}</a>.</p>

    <footer>
        <p>&copy; {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</p>
    </footer>
</body>
</html>
