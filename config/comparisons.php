<?php

// Review provider claims against the linked first-party sources before changing this date.
return [
    'dependabot' => [
        'name' => 'GitHub Dependabot', 'title' => 'Candler vs Dependabot | GitHub and WordPress findings',
        'description' => 'Compare Candler and GitHub Dependabot for dependency alerts, WordPress coverage, team review, and the optional read-only report preview.',
        'summary' => 'Dependabot puts dependency alerts inside GitHub. Candler brings supplied WordPress plugin versions and selected GitHub lockfile dependencies into a shared team review workflow. Dependabot is the more direct fit when your main task is reviewing dependency alerts within GitHub.',
        'rows' => [
            ['Main job', 'Shared WordPress and GitHub inventory, findings, and team decisions.', 'Dependency vulnerability alerts in GitHub repositories.'],
            ['Inputs in scope', 'WordPress plugin versions; root composer.lock and package-lock.json.', 'The repository dependency graph for supported ecosystems.'],
            ['Review context', 'Team findings, source details, decision history, and configured alert destinations.', 'Repository alerts with affected files, severity, and available fix details.'],
            ['Connection today', 'Optional read-only preview for selected repositories.', 'Remains a separate GitHub feature.'],
        ],
        'sections' => [
            ['heading' => 'Choose Dependabot for a GitHub-centered workflow', 'paragraphs' => ['GitHub documents alerts when the dependency graph changes or a new advisory is added. Alerts show affected files and fix information when available. This makes Dependabot useful when the people responsible for updates already work in the repository.', 'Check GitHub’s supported ecosystems for your project. Candler’s narrower root-lockfile importer should not be treated as a replacement for every dependency input GitHub supports.']],
            ['heading' => 'Choose Candler for a mixed WordPress and GitHub inventory', 'paragraphs' => ['A team may manage WordPress sites for clients alongside PHP and JavaScript applications in GitHub. Candler gives those supplied inventories the same review language: matched, clean, and not checked, with source details and a record of decisions.', 'V1 still requires exact software versions. It does not discover installed WordPress plugins from a site address and does not import nested or unsupported lockfiles.']],
            ['heading' => 'Can they work together?', 'paragraphs' => ['Yes. An optional read-only Dependabot preview imports original reports after the owner approves alert access for selected repositories. It shows source evidence and comparison links to related local findings. The preview sends no alerts.', 'GitHub report states and Candler review decisions remain separate. A GitHub dismissal does not mark a local finding fixed. Unknown versions, nested manifests, and ambiguous links stay visible. Keep existing GitHub alerts enabled.']],
            ['heading' => 'Before you switch or add another tool', 'paragraphs' => ['Use one repository to compare coverage, source identifiers, fixed versions, and who receives notifications. The preview retains supplied GitHub report state and evidence; it does not migrate review decisions or write them back. Acknowledging an item in one product does not change it in the other.']],
        ],
        'sources' => [
            ['label' => 'GitHub: Dependabot alerts', 'url' => 'https://docs.github.com/en/code-security/concepts/supply-chain-security/dependabot-alerts'],
            ['label' => 'GitHub: Dependabot alerts API and permissions', 'url' => 'https://docs.github.com/en/rest/dependabot/alerts'],
        ],
    ],
    'snyk' => [
        'name' => 'Snyk', 'title' => 'Candler vs Snyk | Vulnerability tracking for teams',
        'description' => 'Compare Candler’s WordPress and GitHub review workflow with Snyk Open Source. See current limits and requirements for a proposed Snyk connector.',
        'summary' => 'Snyk Open Source focuses on helping developers find, prioritize, and address dependency risks, including license issues. Candler focuses on keeping supplied WordPress and GitHub inventories, known findings, team decisions, and notifications in one place.',
        'rows' => [
            ['Main job', 'A shared inventory and review record for WordPress and selected GitHub dependencies.', 'Developer-focused open-source dependency security and license analysis.'],
            ['Current scope', 'Known vulnerability matching from Wordfence and OSV, with CISA KEV context.', 'Snyk Open Source’s dependency findings and remediation workflow.'],
            ['License analysis', 'Not part of V1.', 'Included in the documented Open Source product scope.'],
            ['Connector requirement', 'No Snyk import in V1. A V2 connector is conditional.', 'Current documentation requires Enterprise access for API use.'],
        ],
        'sections' => [
            ['heading' => 'Choose Snyk when the developer workflow is the main need', 'paragraphs' => ['Snyk describes its Open Source product around finding, ranking, and fixing dependency vulnerabilities and license issues. If your decision includes license policy as well as security, Candler V1 does not offer an equivalent check.', 'This comparison is about Snyk Open Source, not a full review of every product sold under the Snyk name. Check the features and limits of the plan you are considering.']],
            ['heading' => 'Choose Candler for a common review record', 'paragraphs' => ['Candler is intended for teams that want supplied WordPress plugin inventories alongside selected PHP and JavaScript lockfile dependencies. A shared findings record can help owners and reviewers follow decisions without treating a notification as the whole workflow.', 'Candler does not assess whether your application can reach a vulnerable function. It reports known matches for checked versions, keeps source details, and shows gaps when a check cannot complete.']],
            ['heading' => 'What would a Snyk integration add?', 'paragraphs' => ['A proposed V2 connector would read relevant findings from an existing Snyk account. It would start with dependency findings and preserve the original source link, project identity, sync time, and provider status.', 'Snyk currently documents Enterprise API access and recommends service accounts for automation. We would confirm access, region, permission limits, and permitted use before building or promising the connector.']],
            ['heading' => 'Evaluate the extra work, not just the extra findings', 'paragraphs' => ['Check whether the added source helps someone make a better decision. Compare how overlapping reports would be grouped and who owns review in each tool. Candler V1 does not migrate Snyk projects, ignored issues, or historic decisions automatically.']],
        ],
        'sources' => [
            ['label' => 'Snyk: Open Source product', 'url' => 'https://snyk.io/product/open-source-security-management/'],
            ['label' => 'Snyk: API access and authentication', 'url' => 'https://docs.snyk.io/developer-tools/snyk-api/authentication-for-api'],
        ],
    ],
    'patchstack' => [
        'name' => 'Patchstack', 'title' => 'Candler vs Patchstack | WordPress vulnerability monitoring',
        'description' => 'Compare Candler’s inventory and findings workflow with Patchstack’s vulnerability services. Understand monitoring, protection, and the proposed V2 integration.',
        'summary' => 'Patchstack offers vulnerability intelligence and website protection services. Candler records known vulnerability matches and team decisions across supplied WordPress inventories and selected GitHub dependencies. Candler is not a substitute for Patchstack’s protection features.',
        'rows' => [
            ['Main job', 'Inventory, known vulnerability findings, review decisions, and alerts.', 'Vulnerability intelligence and website vulnerability protection.'],
            ['Protection', 'Does not block attacks or apply protective rules.', 'Offers targeted mitigation through its protection services.'],
            ['WordPress source in Candler today', 'Wordfence vulnerability records; not Patchstack records.', 'A separate provider and account.'],
            ['Integration status', 'Proposed for V2, subject to access and permitted use.', 'Offers account and threat-intelligence integration interfaces.'],
        ],
        'sections' => [
            ['heading' => 'Choose Patchstack when protection is part of the job', 'paragraphs' => ['Patchstack’s published services include targeted mitigation rules for vulnerable websites. That is a different job from keeping a findings ledger. If you need those controls, check the protection service and plan that fit your sites.', 'Candler does not intercept web requests, deploy blocking rules, remove malware, or guarantee that a vulnerable component cannot be exploited.']],
            ['heading' => 'Choose Candler when the missing piece is a shared inventory', 'paragraphs' => ['Candler can keep WordPress plugin records beside supported GitHub dependency records, with common review statuses and team notifications. It is useful when the same team needs to track decisions across both types of software.', 'The WordPress inventory must be supplied by the team. A site URL does not create a live plugin inventory. Accurate plugin slugs and exact versions are essential for useful matching.']],
            ['heading' => 'Two possible integration paths need different decisions', 'paragraphs' => ['Patchstack documents an account-oriented App API and a Threat Intelligence API for vulnerability data. Importing a customer’s site findings and licensing a second vulnerability source are different projects; V2 discovery would choose which job to address first.', 'The threat-intelligence options include access activated on request and contract-dependent limits. Candler will not claim access or a partnership until those terms are confirmed.']],
            ['heading' => 'Keep source disagreements visible', 'paragraphs' => ['Adding another source does not mean every reported range or severity will agree. The proposed connector must retain original evidence and distinguish disagreement from missing data. A finding should not be marked resolved merely because one source temporarily stops returning it.']],
        ],
        'sources' => [
            ['label' => 'Patchstack: product and protection services', 'url' => 'https://patchstack.com/'],
            ['label' => 'Patchstack: integration options', 'url' => 'https://docs.patchstack.com/api-solutions/'],
            ['label' => 'Patchstack: Threat Intelligence access', 'url' => 'https://docs.patchstack.com/api-solutions/threat-intelligence-api/extended/'],
        ],
    ],
    'wordfence-central' => [
        'name' => 'Wordfence Central', 'title' => 'Candler vs Wordfence Central | Team security workflows',
        'description' => 'Compare Candler and Wordfence Central for WordPress security workflows. Learn the difference between Candler’s Wordfence data feed and a Central connection.',
        'summary' => 'Wordfence Central helps teams manage security across WordPress sites using Wordfence. Candler combines supplied WordPress plugin versions with supported GitHub dependency inventories and a shared findings workflow. Their current connections and coverage are different.',
        'rows' => [
            ['Main focus', 'Known vulnerability review across supplied WordPress and GitHub inventories.', 'Central management of WordPress sites running Wordfence.'],
            ['Site operations', 'Does not launch Wordfence site scans or manage Wordfence settings.', 'Provides site scan controls and reusable security configuration templates.'],
            ['Notifications', 'Email, Slack, and Microsoft Teams destinations.', 'Documents email, SMS, Slack, and Discord notifications.'],
            ['Wordfence connection', 'Uses the vulnerability data feed, not a customer’s Central account.', 'An independent Wordfence service with its own account and access.'],
        ],
        'sections' => [
            ['heading' => 'Choose Central to manage Wordfence across sites', 'paragraphs' => ['Wordfence Central brings security events and scan results from multiple sites into one view. Its documented controls include starting scans and using templates to manage site security configuration. Teams can share access to those operations.', 'Wordfence describes Central as free for Wordfence users, with audit-log availability depending on site licenses. Check the current license details rather than assuming all site features are included.']],
            ['heading' => 'Choose Candler for the mixed software record', 'paragraphs' => ['Candler V1 puts supplied plugin versions and selected GitHub dependencies into one team inventory. It records known findings, coverage gaps, review decisions, and alert delivery outcomes. It does not configure a site’s Wordfence installation.', 'If the work includes GitHub applications as well as WordPress sites, that shared inventory is the main difference to evaluate. It does not replace the need for site-level protection or accurate inventory collection.']],
            ['heading' => 'The Wordfence feed is not Wordfence Central', 'paragraphs' => ['Candler already uses Wordfence vulnerability records to check supplied plugin versions. This does not connect a customer’s Central sites, scan history, settings, or team membership.', 'A possible Central connector is research only on the public roadmap. It first needs a supported, authorized integration path. No import capability, partner status, or release date is promised.']],
            ['heading' => 'Try the workflow before changing site controls', 'paragraphs' => ['Keep existing site security controls in place. Add a small, accurate plugin inventory to Candler and compare the review experience. V1 does not migrate Central settings or historic scan results, and Candler decisions do not update a Central account.']],
        ],
        'sources' => [
            ['label' => 'Wordfence: Central features and availability', 'url' => 'https://www.wordfence.com/products/wordfence-central/'],
            ['label' => 'Wordfence: Intelligence overview', 'url' => 'https://www.wordfence.com/help/wordfence-intelligence/'],
        ],
    ],
    'dependency-track' => [
        'name' => 'OWASP Dependency-Track', 'title' => 'Candler vs Dependency-Track | Inventory and known risk',
        'description' => 'Compare Candler’s WordPress and GitHub scope with OWASP Dependency-Track’s broader component inventories, and review the proposed V2 connection.',
        'summary' => 'OWASP Dependency-Track analyzes software component inventories supplied through software bills of materials. Candler V1 starts with supplied WordPress plugin versions and two supported GitHub root-lockfile formats. Dependency-Track is a stronger fit when broad component inventory analysis is the main requirement.',
        'rows' => [
            ['Inventory inputs', 'WordPress plugin versions and root composer.lock or package-lock.json files.', 'CycloneDX software bills of materials covering broader component types.'],
            ['Main workflow', 'Team findings, coverage gaps, review history, and notifications.', 'Component inventory analysis and security, license, and policy workflows.'],
            ['SBOM imports', 'Not part of V1.', 'A core platform input.'],
            ['Connection today', 'No Dependency-Track connector in V1.', 'An existing deployment can expose its documented integration API.'],
        ],
        'sections' => [
            ['heading' => 'Choose Dependency-Track for a broader component portfolio', 'paragraphs' => ['Dependency-Track is built around software bills of materials, often called SBOMs: structured lists of what software contains. Its published scope includes vulnerability analysis, license risk, policy checks, and ongoing portfolio monitoring.', 'If you already produce CycloneDX inventories for many projects, evaluate that native workflow first. Candler V1 does not offer equivalent SBOM ingestion or policy enforcement.']],
            ['heading' => 'Choose Candler for its specific starting inputs', 'paragraphs' => ['Candler is focused on teams managing WordPress plugin inventories and selected PHP or JavaScript GitHub projects. It imports supported root lockfiles and gives those components a common findings and review history.', 'This narrower coverage has limits. It does not imply that containers, operating systems, firmware, every package ecosystem, or every build artifact have been checked. Unsupported or missing inputs must remain visible.']],
            ['heading' => 'What a connection could look like', 'paragraphs' => ['A proposed V2 connector would read selected projects from an existing Dependency-Track installation. Its documented integration interface uses generated keys. It would not require replacing the customer’s current inventory producer.', 'Before implementation, Candler would need to verify the deployed API version, component identities, project boundaries, permissions, and safe connection to the host. No live connector or automatic project migration is available in V1.']],
            ['heading' => 'Decide where decisions belong', 'paragraphs' => ['When two tools track the same report, their states can mean different things. The first connector would be read-only: source findings remain evidence, while Candler review decisions stay local. Writing decisions back to another system is outside the initial V2 scope.']],
        ],
        'sources' => [
            ['label' => 'Dependency-Track: platform and inventory scope', 'url' => 'https://dependencytrack.org/'],
            ['label' => 'Dependency-Track: REST integration', 'url' => 'https://docs.dependencytrack.org/integrations/rest-api/'],
        ],
    ],
];
