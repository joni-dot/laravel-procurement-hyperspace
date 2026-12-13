// Matches database/seeders/BrowserTestSeeder.php. The database is emptied before
// every run, so the first supplier and contract always have id 1.
export const password = 'password';

// Every company page lives under the company's address; the seeder creates this company.
export const company = '/browser-test';

export const users = {
    admin: 'admin@browser-test.example',
    buyer: 'buyer@browser-test.example',
    viewer: 'viewer@browser-test.example',
} as const;

// Platform admins must use two-factor sign-in; sign-in.setup.ts computes the code from this secret.
export const platformAdmin = {
    email: 'platform@browser-test.example',
    twoFactorSecret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
} as const;

// The seeder creates the company as "Browser Test Co" and the admin renames it, for the audit log test.
export const auditLog = {
    url: `${company}/admin/audit-log`,
    oldCompanyName: 'Browser Test Co',
    newCompanyName: 'Browser Test Company',
    admin: 'Browser Admin',
} as const;

// A second company of the buyer, for the company switcher test.
export const otherCompany = {
    name: 'Browser Other Company',
    url: '/browser-other',
    supplierName: 'Other Company Supplier',
} as const;

// A company that has invited the viewer, for the invitations test.
export const inviteCompany = {
    name: 'Browser Invite Company',
    url: '/browser-invite',
} as const;

// A second company that has invited the viewer, for the test that declines.
export const declineCompany = {
    name: 'Browser Decline Company',
    // The invitation email's link (BrowserTestSeeder seeds its token).
    link: '/invitation/browser-decline-invitation-link',
} as const;

// Companies of their own for the onboarding tests, each with one admin and nothing done yet.
// Their admins have no saved sign-in; a test that needs them signs in itself.
export const importCompany = {
    name: 'Browser Import Company',
    url: '/browser-import',
    admin: 'importer@browser-test.example',
} as const;

export const onboardingCompany = {
    name: 'Browser Onboarding Company',
    url: '/browser-onboarding',
    admin: 'newcomer@browser-test.example',
} as const;

// A company whose admins have all left, with two members, for the platform test that makes one its admin.
export const companyWithoutAdmin = {
    name: 'Browser Rescue Company',
    search: 'browser-rescue',
    member: 'Browser Rescue Member',
    memberEmail: 'rescue-member@browser-test.example',
} as const;

// A suspended company whose only member belongs to no other company, for the suspended page test.
// The member has no saved sign-in; the test signs in itself.
export const suspendedCompany = {
    name: 'Browser Paused Company',
    url: '/browser-paused',
    member: 'paused-member@browser-test.example',
} as const;

// A company whose admin deactivates its member, for the test that Back then shows nothing of it.
// Neither has a saved sign-in; the test signs both in itself.
export const losingCompany = {
    name: 'Browser Leaving Company',
    url: '/browser-leaving',
    admin: 'leaving-admin@browser-test.example',
    member: 'leaving-member@browser-test.example',
    memberName: 'Browser Leaving Member',
    supplierName: 'Leaving Company Supplier',
} as const;

export const seeded = {
    supplierUrl: `${company}/suppliers/1`,
    supplierName: 'Browser Test Supplier',
    contractUrl: `${company}/suppliers/1/contracts/1`,
    contractTitle: 'Confidential browser test contract',
    contractValue: '123456',
    spendAmount: '987654',
    requiredCertificate: 'ISO 9001',
    supplierComment: 'Browser test supplier comment',
    contractComment: 'Secret negotiation note',
    busySupplierUrl: `${company}/suppliers/2`,
    busySupplierCommentCount: 25,
} as const;

// More than one page (25 a page), all archived so only the archived list shows them.
export const archivedSuppliers = {
    count: 30,
    namePrefix: 'Archived Paging Supplier',
} as const;

// ---- Projects module (BrowserTestProjects.php). Project ids are those inside the browser test company.
// The project tests' "member" is users.viewer: a company viewer whose rights come from project roles.

// A company viewer who is project manager everywhere. Has no saved sign-in; a test that needs them signs in itself.
export const manager = 'manager@browser-test.example';

export const projects = {
    // The member is a viewer here.
    visible: { id: 1, name: 'Browser Project', code: 'BP1' },
    // The member does not belong to this one.
    hidden: { id: 2, name: 'Hidden Project', code: 'HP2' },
    // For the package tests. The member is a viewer here too.
    packages: { id: 3, name: 'Package Project', code: 'PP3' },
    // For the milestone list tests, which change its milestones. The member is a viewer here.
    milestones: { id: 4, name: 'Milestone Project', code: 'MP4' },
    // For the notification tests. The member is a buyer here.
    notifications: { id: 5, name: 'Notification Project', code: 'NP5' },
    // For the risk tests. The member is a viewer here.
    risk: { id: 6, name: 'Risk Project', code: 'RP6' },
    // For the risk check tests. The member and the admin are package owners here.
    riskCheck: { id: 7, name: 'Risk Check Project', code: 'RC7' },
    // 300 packages, "Long list item 001" to "Long list item 300". The member is a viewer here.
    longList: {
        id: 8,
        name: 'Long List Project',
        code: 'LL8',
        packageCount: 300,
    },
    // For the package list's sorting test. The member is a viewer here. Its packages, in tree order:
    // Walls (Zinc coating, Anchor plate, Mid beam), Base (Bolts), Doors. Only Anchor plate has an owner.
    sorting: {
        id: 11,
        name: 'Sorting Project',
        code: 'SO11',
        treeOrder: [
            'Walls',
            'Zinc coating',
            'Anchor plate',
            'Mid beam',
            'Base',
            'Bolts',
            'Doors',
        ],
    },
} as const;

// Every number of the dashboard project, as ProjectAttention counts them. The member is a package owner
// here and owns "Overdue order" (Order placed 3 days ago) and "Coming delivery" (delivery in 5 days).
export const dashboardProject = {
    id: 9,
    name: 'Dashboard Project',
    code: 'DP9',
    tiles: {
        total: 6,
        open: 5,
        red: 2, // Overdue order, Flagged switchgear
        amber: 2, // Buyerless cable, Undated panel
        overdue: 1, // Overdue order
        dueSoon: 1, // Coming delivery
        missingPeople: 1, // Buyerless cable
        noNeedDate: 1, // Undated panel
        flagged: 1, // Flagged switchgear
    },
    memberActions: [
        {
            kind: 'overdue',
            title: 'Overdue order',
            milestone: 'Order placed',
            daysAgo: 3,
        },
        {
            kind: 'coming_up',
            title: 'Coming delivery',
            milestone: 'Delivered from supplier',
            daysLeft: 5,
        },
    ],
} as const;

// The packages of the risk check project. Both have plenty of time before their need date at the start.
export const riskCheckPackages = {
    // The member owns it.
    watchedTank: {
        number: 'RC7-0001',
        title: 'Watched tank',
        needDate: '2099-06-01',
        forecast: '2099-01-01',
    },
    // The admin owns it. Its order was expected two days before the database was filled, and its delivery
    // is expected three days after, so it is red and the admin starts with three notifications about it.
    remindedCompressor: {
        number: 'RC7-0002',
        title: 'Reminded compressor',
        orderDaysAgo: 2,
        deliveryInDays: 3,
    },
} as const;

// A cancelled package and its sub-package, which counts as finished because of it. Open them by title.
export const finishedParentProject = {
    id: 10,
    name: 'Finished Parent Project',
    code: 'FP10',
    cancelledParent: 'Cancelled frame',
    subPackage: 'Leftover bolts',
} as const;

// The packages of the risk project, in list order. "Overdue pump" is a sub-package of "Main skid".
export const riskPackages = {
    mainSkid: { id: 3, title: 'Main skid' },
    overduePump: { id: 4, title: 'Overdue pump', overdueOrder: '2020-01-15' },
    unownedCrate: { id: 5, title: 'Unowned crate' },
    calmValve: { id: 6, title: 'Calm valve' },
} as const;

// The only package at the start, in the package project.
export const seededPackage = {
    id: 1,
    number: 'PP3-MEC-0001',
    title: 'Seeded pump',
    // Its only milestone date at the start.
    installedForecast: '2027-09-30',
} as const;

// The first package of the notification project. Nobody owns or buys it.
export const notifiedPackage = {
    number: 'NP5-MEC-0001',
    title: 'Notified valve',
} as const;

// Eleven more packages of the notification project, "Summary pump 01" to "Summary pump 11", which the member owns
// and buys. Each has 151 days to spare; an amber warning above that turns them all amber at once.
export const summaryPackages = { count: 11, daysToSpare: 151 } as const;

// The suppliers on packages (Sourcing). The member is a viewer in the sourcing project and doesn't belong to the
// hidden one. Open the projects and packages by name.
export const sourcing = {
    project: 'Sourcing Project',
    hiddenProject: 'Hidden Sourcing Project',
    // Nothing on it at the start; the manager adds suppliers to it in the test.
    openPackage: 'Sourced boiler',
    // Its chosen supplier is blocked, so it is amber for that alone. Another supplier is asked for a quote.
    blockedPackage: 'Blocked supplier pump',
    hiddenPackage: 'Hidden sourced crane',
    offerSupplier: 'Sourcing Offer Supplier',
    spareSupplier: 'Sourcing Spare Supplier',
    askedSupplier: 'Sourcing Asked Supplier',
    blockedSupplier: 'Sourcing Blocked Supplier',
    blockedNote: 'Ordered before the block',
} as const;

// A certificate reminder in the admin's bell about seeded.supplierName (BrowserTestSeeder::addSupplierNotification).
export const supplierNotification = {
    supplierName: 'Browser Test Supplier',
    certificateType: 'Fire safety',
    expiresInDays: 20,
} as const;
