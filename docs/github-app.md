# Connect your own GitHub App

Create a GitHub App under the account or organization that controls your Candler instance. Grant **Metadata: read** and **Contents: read**. Subscribe to push and installation changes, set the webhook URL to `https://your-installation.example.test/api/webhooks/github`, and set a unique webhook secret. Use a URL you own and follow [GitHub's app registration guide](https://docs.github.com/en/apps/creating-github-apps/registering-a-github-app/registering-a-github-app).

Use the callback path defined by your installation's `php artisan route:list --path=github` output. Configure `GITHUB_APP_ID`, `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_PRIVATE_KEY_PATH`, and `GITHUB_APP_WEBHOOK_SECRET` in your private environment. Keep the private key outside the web root. Rebuild the configuration cache after changing settings if your installation uses it.

Install the GitHub App only on repositories you want to scan. Sign in to Candler as a team owner or admin, open **Connect GitHub**, authorize the app, and select repositories. The scanner reads supported root lockfiles and does not execute repository code.
