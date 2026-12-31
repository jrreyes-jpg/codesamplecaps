<?php
session_start();
require_once __DIR__ . '/../../config/service_areas.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/service_barangays.php';
require_once __DIR__ . '/../../config/service_location_dataset.php';
require_once __DIR__ . '/../../config/inquiry_preferred_date.php';
require_once __DIR__ . '/../../config/inquiry_budget.php';
require_once __DIR__ . '/../../config/inquiry_service_categories.php';
require_once __DIR__ . '/../../config/inquiry_email_verification.php';

// Suriin ang GitHub bago gamitin ang huling valid na location data.
service_location_dataset_maybe_refresh(true);
$serviceHierarchy = service_area_hierarchy();
$serviceBarangays = service_barangays_hierarchy($conn);
$preferredInspectionDateRange = inquiry_preferred_date_range();
$inquiryFormStyleVersion = (string)(filemtime(__DIR__ . '/../css/index.css') ?: 1);
$inquiryFormScriptVersion = (string)(filemtime(__DIR__ . '/../js/index.js') ?: 1);
$verifiedInquiryState = inquiry_email_verification_state('public_inquiry_email_verified');
$verifiedInquiryEmail = mb_strtolower(trim((string)($verifiedInquiryState['email'] ?? '')), 'UTF-8');
$verifiedInquiryExpiresAt = $verifiedInquiryState
    ? (int)($verifiedInquiryState['verified_at'] ?? 0) + inquiry_email_verification_lifetime_seconds()
    : 0;

if (empty($_SESSION['inquiry_form_token'])) {
    $_SESSION['inquiry_form_token'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Edge Automation Technology Services, Co. - Professional engineering automation and technology solutions">
    <title>Edge Automation Technology Services, Co.</title>
    <link rel="preload" href="../../IMAGES/edge.jpg" as="image">
    <link rel="stylesheet" href="../css/loader.css?v=<?php echo rawurlencode((string)filemtime(__DIR__ . '/../css/loader.css')); ?>">
    <noscript><link rel="stylesheet" href="../css/loader-no-js.css"></noscript>
    <link rel="stylesheet" href="../css/index.css?v=<?php echo rawurlencode($inquiryFormStyleVersion); ?>">
    <link rel="stylesheet" href="/codesamplecaps/SHARED/inquiry-form/css/inquiry-form.css?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/inquiry-form/css/inquiry-form.css') ?: 1)); ?>">
    <link rel="stylesheet" href="../css/public-confirmation.css">
    <link rel="stylesheet" href="/codesamplecaps/SHARED/email-otp/css/email-otp.css?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/email-otp/css/email-otp.css') ?: 1)); ?>">
    <link rel="stylesheet" href="/codesamplecaps/SHARED/email-verification/css/email-verification.css?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/email-verification/css/email-verification.css') ?: 1)); ?>">
    <link rel="stylesheet" href="/codesamplecaps/SHARED/action-loading/css/action-loading.css?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/action-loading/css/action-loading.css') ?: 1)); ?>">
    <link rel="icon" type="image/png" href="/codesamplecaps/IMAGES/edge-favicon.png?v=1">

</head>
<body>
    <a href="#home" class="skip-link">Skip to content</a>
    <div class="page-loader" id="pageLoader" role="status" aria-live="polite" aria-label="Loading page">
        <div class="page-loader__content">
            <div class="page-loader__scene" aria-hidden="true">
                <div class="page-loader__floor"></div>
                <div class="page-loader__orbit page-loader__orbit--horizontal"></div>
                <div class="page-loader__orbit page-loader__orbit--vertical"></div>
                <div class="page-loader__orbit page-loader__orbit--tilted"></div>
                <div class="page-loader__cube">
                    <span class="page-loader__cube-face page-loader__cube-face--front"></span>
                    <span class="page-loader__cube-face page-loader__cube-face--back"></span>
                    <span class="page-loader__cube-face page-loader__cube-face--right"></span>
                    <span class="page-loader__cube-face page-loader__cube-face--left"></span>
                    <span class="page-loader__cube-face page-loader__cube-face--top"></span>
                    <span class="page-loader__cube-face page-loader__cube-face--bottom"></span>
                </div>
                <div class="page-loader__logo-disk">
                    <img src="../../IMAGES/edge.jpg" alt="" class="page-loader__logo">
                </div>
                <span class="page-loader__spark page-loader__spark--one"></span>
                <span class="page-loader__spark page-loader__spark--two"></span>
                <span class="page-loader__spark page-loader__spark--three"></span>
            </div>
            <div class="page-loader__meta">
                <span class="page-loader__text">Edge Automation Technology Services, Co.</span>
                <span class="page-loader__rail" aria-hidden="true">
                    <span class="page-loader__rail-fill"></span>
                </span>
            </div>
        </div>
    </div>

    <script src="../js/loader.js?v=<?php echo rawurlencode((string)filemtime(__DIR__ . '/../js/loader.js')); ?>"></script>

    <!-- Navigation -->
    <nav class="navbar">
        <div class="nav-container">
            <a href="#home" class="nav-logo" aria-label="Edge Automation home">
                <img src="../../IMAGES/edge.jpg" alt="Edge Automation logo" class="logo-img" decoding="async">
                <span class="logo-text">EDGE AUTOMATION</span>
            </a>
            <ul class="nav-menu" id="primaryNav">
                <li class="mobile-menu-brand" aria-hidden="true">
                    <img src="../../IMAGES/edge.jpg" alt="" loading="lazy" decoding="async">
                    <span>Edge Automation</span>
                </li>
                <li><a href="#home" class="nav-link">Home</a></li>
                <li><a href="#about" class="nav-link">About</a></li>
                <li><a href="#services" class="nav-link">Services</a></li>
                <li><a href="#projects" class="nav-link">Projects</a></li>
                <li><a href="#contact" class="nav-link">Contact</a></li>
                <?php if (empty($_SESSION['user_id'])): ?>
                    <li class="mobile-only"><a href="login.php" class="nav-link btn btn-primary">Login</a></li>
                <?php endif; ?>
            </ul>

           <div class="nav-actions">
        <a href="login.php" class="btn btn-primary">Login</a>
</div>
            <button class="hamburger" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="primaryNav">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
    </nav>

    <main>
    <!-- Hero Section -->
    <section id="home" class="hero">
        <div class="hero-content">
            <span class="hero-kicker">Edge Automation Technology Services, Co.</span>
            <h1 class="hero-title">Industrial Automation & Engineering Solutions</h1>
            <p class="hero-subtitle">Electrical, mechanical, controls, and utility systems built for reliable plant operations.</p>
            <div class="cta-buttons">
                <button class="btn btn-primary" id="consultBtn">Request Consultation</button>
                <a href="#services" class="btn btn-secondary">View Services</a>
            </div>
        </div>
    </section>

    <!-- About Section -->
    <section id="about" class="about">
        <div class="container">
            <h2 class="section-title">About Us</h2>
            <div class="about-content">
                <p class="about-text">
                    Edge Automation Technology Services, Co. supports industrial plants and facilities through practical electrical, mechanical, automation, and utility engineering work.
                </p>
                <p class="about-text">
                    Our team focuses on field-ready execution: troubleshooting, installation, commissioning, preventive maintenance, and system improvements that help keep operations reliable.
                </p>
            </div>
        </div>
    </section>

    <!-- Services Section -->
    <section id="services" class="services">
        <div class="container">
            <h2 class="section-title">Our Services</h2>
            <p class="services-intro">
                We engineer field-ready systems that reduce downtime, improve plant visibility, and keep critical operations running with confidence.
            </p>
            <div class="services-grid">
                <article class="service-card">
                    <span class="service-tag">Plant Utilities</span>
                    <div class="service-icon">&#9881;</div>
                    <h3>Mechanical Engineering</h3>
                    <p class="service-summary">Utility, HVAC, fire protection, and maintenance support for facilities.</p>
                    <ul class="service-list">
                        <li>Utility Systems (Air, Water, Steam)</li>
                        <li>Fire Protection Systems</li>
                        <li>Diesel Generator Systems</li>
                        <li>Cleanroom Systems</li>
                        <li>HVAC Solutions</li>
                        <li>Preventive Maintenance</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>

                <article class="service-card">
                    <span class="service-tag">Power Systems</span>
                    <div class="service-icon">&#9889;</div>
                    <h3>Electrical Engineering</h3>
                    <p class="service-summary">Power distribution, analysis, panels, and electrical reliability work.</p>
                    <ul class="service-list">
                        <li>Electrical Power System Analysis</li>
                        <li>Voltage Drop Calculations</li>
                        <li>Load Distribution Design</li>
                        <li>Arc Flash Studies</li>
                        <li>Transformer Installation</li>
                        <li>Capacitor Banks & Panels</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>

                <article class="service-card">
                    <span class="service-tag">Automation</span>
                    <div class="service-icon">&#129302;</div>
                    <h3>Electronics & Automation</h3>
                    <p class="service-summary">Automation, security, cabling, and machine integration support.</p>
                    <ul class="service-list">
                        <li>Factory Automation Systems</li>
                        <li>Building Management Systems</li>
                        <li>CCTV & Security Solutions</li>
                        <li>Structured Cabling</li>
                        <li>Fire Detection & Alarms</li>
                        <li>Production Machine Integration</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>

                <article class="service-card">
                    <span class="service-tag">Controls</span>
                    <div class="service-icon">&#128187;</div>
                    <h3>PLC, SCADA & Controls</h3>
                    <p class="service-summary">Controls programming, panels, HMI, SCADA, and commissioning.</p>
                    <ul class="service-list">
                        <li>PLC Programming & Commissioning</li>
                        <li>HMI and SCADA Development</li>
                        <li>Control Panel Design & Assembly</li>
                        <li>Motor Control Center Integration</li>
                        <li>Instrumentation Calibration Support</li>
                        <li>Remote Monitoring Dashboards</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>

                <article class="service-card">
                    <span class="service-tag">Energy</span>
                    <div class="service-icon">&#9728;</div>
                    <h3>Energy & Solar Solutions</h3>
                    <p class="service-summary">Solar, energy audits, power quality, and backup optimization.</p>
                    <ul class="service-list">
                        <li>Solar PV System Design</li>
                        <li>On-Grid and Hybrid Installations</li>
                        <li>Energy Audits & Load Profiling</li>
                        <li>Power Quality Improvement</li>
                        <li>Preventive Solar Maintenance</li>
                        <li>Backup Power Optimization</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>

                <article class="service-card service-card-highlight">
                    <span class="service-tag">Modernization</span>
                    <div class="service-icon">&#128295;</div>
                    <h3>Technical Support & Modernization</h3>
                    <p class="service-summary">Retrofits, troubleshooting, documentation, testing, and turnover.</p>
                    <ul class="service-list">
                        <li>Machine Retrofits and Upgrades</li>
                        <li>Troubleshooting of Critical Systems</li>
                        <li>Plant Expansion Technical Support</li>
                        <li>Documentation, Testing & Turnover</li>
                        <li>Preventive and Corrective Maintenance</li>
                        <li>End-to-End Project Execution</li>
                    </ul>
                    <button class="service-more" type="button" aria-expanded="false">View details</button>
                </article>
            </div>
        </div>
    </section>

    <!-- Specialized Projects Section -->
    <section id="projects" class="projects">
        <div class="container">
            <h2 class="section-title">Completed Projects & Capabilities</h2>
            <p class="projects-intro">
                Field-proven engineering work by Edge Automation, covering utility systems, process piping, HVAC, water treatment, and electrical control solutions.
            </p>
            <div class="projects-grid">
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/1b222ae1-9eda-40a8-ab37-a916e4967da3.jpg">
                        <img src="../../IMAGES/1b222ae1-9eda-40a8-ab37-a916e4967da3.jpg" alt="Industrial utility equipment and process piping installation" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">01</span>
                            <h4>Utility Systems Installation</h4>
                            <p>Air, water, and process utility setup for reliable plant operations.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/49f05bef-5847-4f8e-a281-605581193654.jpg">
                        <img src="../../IMAGES/49f05bef-5847-4f8e-a281-605581193654.jpg" alt="Industrial filtration and water treatment piping system" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">02</span>
                            <h4>Water Treatment Systems</h4>
                            <p>Filtration, tanks, valves, and piping works for process water support.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/58f07dbc-5a25-4798-86bb-315d23d8b2fc.jpg">
                        <img src="../../IMAGES/58f07dbc-5a25-4798-86bb-315d23d8b2fc.jpg" alt="Outdoor industrial skid equipment with control cabinet" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">03</span>
                            <h4>Skid & Equipment Integration</h4>
                            <p>Packaged systems, control cabinets, and plant-side equipment installation.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/8708f0f0-f58a-4913-9686-76237dba2620.jpg">
                        <img src="../../IMAGES/8708f0f0-f58a-4913-9686-76237dba2620.jpg" alt="Electrical control panel with industrial piping system" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">04</span>
                            <h4>Electrical Controls</h4>
                            <p>Control panel wiring, commissioning, and automation support.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/961699e2-5901-461b-aaef-8696c3f965b7.jpg">
                        <img src="../../IMAGES/961699e2-5901-461b-aaef-8696c3f965b7.jpg" alt="Industrial water treatment line with filtration tanks and piping" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">05</span>
                            <h4>Process Piping Works</h4>
                            <p>Clean routing, installation, and improvement of industrial piping lines.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/b6b1dc8e-df1d-40e8-b5cc-aa73962d9908.jpg">
                        <img src="../../IMAGES/b6b1dc8e-df1d-40e8-b5cc-aa73962d9908.jpg" alt="HVAC ducting installation inside an industrial facility" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">06</span>
                            <h4>HVAC & Ducting</h4>
                            <p>Ventilation, ducting, and environmental support systems for facilities.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/c797a630-029b-4486-a1e2-cde9ed4ab8c6.jpg">
                        <img src="../../IMAGES/c797a630-029b-4486-a1e2-cde9ed4ab8c6.jpg" alt="Industrial water treatment equipment and piping assembly" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">07</span>
                            <h4>System Modernization</h4>
                            <p>Equipment upgrades and integration work for existing production utilities.</p>
                        </div>
                    </a>
                </article>
                <article class="project-item">
                    <a class="project-link" href="../../IMAGES/cc6bd15e-e5fe-4f90-b70d-c41b257f2853.jpg">
                        <img src="../../IMAGES/cc6bd15e-e5fe-4f90-b70d-c41b257f2853.jpg" alt="Industrial control panel with switches and meters" loading="lazy" decoding="async">
                        <div class="project-content">
                            <span class="project-number">08</span>
                            <h4>Machine Controls</h4>
                            <p>Panel controls, instrumentation, and operator-ready machine interfaces.</p>
                        </div>
                    </a>
                </article>
            </div>
        </div>
    </section>

    <!-- Technology Partners -->
    <section class="partners" aria-labelledby="partnersTitle">
        <div class="container">
            <h2 class="section-title" id="partnersTitle">Technology Partners</h2>
            <p class="partners-intro">
                We work with trusted industrial brands and automation technologies for practical, plant-ready solutions.
            </p>
            <figure class="partners-visual">
                <a class="partners-link image-lightbox-link" href="../../IMAGES/Edge Partner.png" data-lightbox-title="Technology Partners" aria-label="View technology partners image">
                    <img src="../../IMAGES/Edge Partner.png" alt="Edge Automation technology partners including Mitsubishi Electric, Epson, Keyence, and Buhler" loading="lazy" decoding="async">
                </a>
            </figure>
        </div>
    </section>

    <!-- Why Choose Us -->
    <section class="why-choose">
        <div class="container">
            <h2 class="section-title">Why Choose Us</h2>
            <p class="why-intro">
                Practical engineering support for teams that need reliable uptime, clean execution, and clear project turnover.
            </p>
            <div class="features-grid">
                <article class="feature">
                    <div class="feature-icon">&#127942;</div>
                    <h4>Field Experience</h4>
                    <p>Hands-on work across plant utilities, controls, and facility systems.</p>
                </article>
                <article class="feature">
                    <div class="feature-icon">&#9989;</div>
                    <h4>Reliable Execution</h4>
                    <p>Planned work, stable operation, and cleaner handover documentation.</p>
                </article>
                <article class="feature">
                    <div class="feature-icon">&#128200;</div>
                    <h4>Scalable Solutions</h4>
                    <p>Support that can grow with upgrades, expansions, and future plant needs.</p>
                </article>
                <article class="feature">
                    <div class="feature-icon">&#128295;</div>
                    <h4>End-to-End Support</h4>
                    <p>From troubleshooting and installation to testing and documentation.</p>
                </article>
                <article class="feature">
                    <div class="feature-icon">&#128737;</div>
                    <h4>Preventive Maintenance</h4>
                    <p>Support that helps reduce downtime and recurring equipment issues.</p>
                </article>
                <article class="feature">
                    <div class="feature-icon">&#128161;</div>
                    <h4>Innovation</h4>
                    <p>Practical technology improvements matched to real operational problems.</p>
                </article>
            </div>
        </div>
    </section>

    <!-- Contact Section -->
    <section id="contact" class="contact">
        <div class="container">
            <h2 class="section-title">Client & Project Inquiries</h2>
            <div class="contact-content">
                <div class="contact-card contact-card-main">
                    <h3>Talk to Edge Automation</h3>
                    <p>
                        Share your plant, facility, or equipment requirement and our team will guide you through the next practical step.
                    </p>
                    <div class="contact-actions">
                        <button class="contact-action contact-action-primary" id="consultBtnSecondary" type="button">Request Consultation</button>
                    </div>
                </div>
            </div>
        </div>
    </section>
    </main>

    <div class="mobile-contact-bar" aria-label="Quick contact actions">
        <a href="tel:+639178789571">Call</a>
        <a href="https://invite.viber.com/?number=639178789571" target="_blank" rel="noopener noreferrer">Viber</a>
        <a href="https://www.facebook.com/profile.php?id=61594273893976" target="_blank" rel="noopener noreferrer">Facebook</a>
        <button id="consultBtnMobile" type="button">More</button>
    </div>
    <!-- Footer -->
    <footer class="footer">
        <div class="container footer-inner">
            <div class="footer-column footer-contact">
                <h3>Contact Information</h3>
                <div class="footer-contact-details">
                    <p>Edge Automation Technology Services, Co.</p>
                    <a href="tel:+639178789571">&#128222; 0917 878 9571</a>
                    <a href="mailto:ejimenez.edge@gmail.com">&#9993;&#65039; ejimenez.edge@gmail.com</a>
                </div>
            </div>
            <div class="footer-column footer-location">
                <h3>Location</h3>
                <p>Blk2 Lot 29 Valencia St. Camella Dos Rios, Brgy. Pittland, Cabuyao, Laguna</p>
                <a class="footer-map-link" href="https://maps.app.goo.gl/kcixNkEf1fwisP6u8" target="_blank" rel="noopener noreferrer">View on Google Maps &#8599;</a>
            </div>
            <div class="footer-column">
                <h3>Navigation</h3>
                <nav class="footer-links" aria-label="Footer navigation">
                    <a href="#home">Home</a>
                    <a href="#about">About</a>
                    <a href="#services">Services</a>
                    <a href="#projects">Projects</a>
                    <a href="#contact">Contact</a>
                    <a href="login.php">Login</a>
                </nav>
            </div>
            <div class="footer-column">
                <h3>Socials</h3>
                <div class="footer-social" aria-label="Contact and social links">
                    <a href="https://www.facebook.com/profile.php?id=61594273893976" target="_blank" rel="noopener noreferrer" aria-label="Facebook">
                        <img src="../../IMAGES/fb.png" alt="" loading="lazy" decoding="async">
                    </a>
                    <a href="https://invite.viber.com/?number=639178789571" target="_blank" rel="noopener noreferrer" aria-label="Viber">
                        <img src="../../IMAGES/viber.jpg" alt="" loading="lazy" decoding="async">
                    </a>
                    <a href="mailto:ejimenez.edge@gmail.com?subject=Request%20Consultation" aria-label="Email">
                        <img src="../../IMAGES/gmail.jpg" alt="" loading="lazy" decoding="async">
                    </a>
                </div>
            </div>
            <p class="footer-copy">&copy; 2026 Edge Automation Technology Services, Co. | Capstone Project by Group 11</p>
        </div>
    </footer>

<div id="projectLightbox" class="project-lightbox" aria-hidden="true" role="dialog" aria-modal="true" aria-label="Project image viewer">
    <button class="project-lightbox-close" type="button" aria-label="Close project viewer">&times;</button>
    <button class="project-lightbox-nav project-lightbox-prev" type="button" aria-label="Previous project image">&#8249;</button>
    <figure class="project-lightbox-figure">
        <img id="projectLightboxImage" src="" alt="">
        <figcaption id="projectLightboxCaption"></figcaption>
    </figure>
    <button class="project-lightbox-nav project-lightbox-next" type="button" aria-label="Next project image">&#8250;</button>
</div>

<div id="consultModal" class="consult-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="consultModalTitle">
    <div class="consult-modal-content">
        <h3 id="consultModalTitle">How would you like to reach us?</h3>
        <p>Choose the channel that fits your request.</p>

        <div class="consult-buttons">
            <a href="tel:+639178789571" class="consult-option consult-option-fast" aria-label="Call Edge Automation">
                <strong>Fastest</strong>
                <span>Call 0917 878 9571</span>
            </a>

<a href="https://www.facebook.com/profile.php?id=61594273893976" target="_blank" rel="noopener noreferrer" class="consult-option" aria-label="Facebook">                <img src="../../IMAGES/fb.png" alt="Facebook Messenger" loading="lazy" decoding="async">
                <strong>Facebook</strong>
                <span>Message the page</span>
            </a>

<a href="https://invite.viber.com/?number=639178789571" target="_blank" rel="noopener noreferrer" class="consult-option" aria-label="Viber">                <img src="../../IMAGES/viber.jpg" alt="Viber" loading="lazy" decoding="async">
                <strong>Viber</strong>
                <span>Start a chat</span>
            </a>

<a href="https://mail.google.com/mail/?view=cm&fs=1&to=ejimenez.edge@gmail.com&su=Request%20Consultation&body=Hello%20Edge%20Automation,%20I%20would%20like%20to%20request%20a%20consultation." target="_blank" class="consult-option">
    <img src="../../IMAGES/gmail.jpg" alt="Email" loading="lazy" decoding="async">
    <strong>Email</strong>
    <span>Send project details</span>
</a>

            <button id="openInquiryModal" class="consult-option consult-option-button" type="button">
                <img src="../../IMAGES/edge.jpg" alt="" loading="lazy" decoding="async">
                <strong>Inquiry</strong>
                <span>Fill out quotation request</span>
            </button>
        </div>

        <button id="closeConsult" class="consult-close" type="button">Close</button>
    </div>
</div>

<div id="inquiryModal" class="consult-modal inquiry-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="inquiryModalTitle">
    <div class="consult-modal-content inquiry-modal-content">
        <button id="closeInquiryModalX" class="modal-x-button" type="button" aria-label="Close inquiry form">&times;</button>
        <div class="inquiry-modal-head">
            <span class="section-kicker">Quotation Request</span>
            <h3 id="inquiryModalTitle">Inquiry and Quotation Request</h3>
            <p>Send your site details so Edge Automation can review your request.</p>
        </div>

        <form class="inquiry-form js-inquiry-form" action="submit_inquiry.php" method="POST" novalidate data-verified-email="<?php echo htmlspecialchars($verifiedInquiryEmail, ENT_QUOTES, 'UTF-8'); ?>" data-verified-email-expires-at="<?php echo $verifiedInquiryExpiresAt; ?>">
            <input type="hidden" name="inquiry_form_token" value="<?php echo htmlspecialchars($_SESSION['inquiry_form_token'], ENT_QUOTES, 'UTF-8'); ?>">

            <div class="inquiry-grid inquiry-grid--contact-details" data-inquiry-contact-details>
                <label>
                    <span>First Name <b class="required-mark">*</b></span>
                    <span class="inquiry-validation-control">
                        <input id="inquiryContactPerson" type="text" name="first_name" data-label="First Name" data-name-part data-persistent-valid-check required maxlength="60" autocomplete="given-name" placeholder="First name">
                        <span class="inquiry-validation-check" aria-hidden="true"></span>
                    </span>
                    <small class="field-error"></small>
                </label>

                <label><span>Last Name <b class="required-mark">*</b></span><input type="text" name="last_name" data-label="Last Name" data-name-part required maxlength="60" autocomplete="family-name" placeholder="Last name"><small class="field-error"></small></label>
                <label><span>Middle Name (Optional)</span><input type="text" name="middle_name" data-label="Middle Name" data-name-part maxlength="60" autocomplete="additional-name" placeholder="Middle name"><small class="field-error"></small></label>
                <label><span>Suffix (Optional)</span><input type="text" name="suffix" data-label="Suffix" data-name-part maxlength="20" placeholder="e.g., Jr. or III"><small class="field-error"></small></label>

                <label>
                    <span>Company / Organization Name</span>
                    <input type="text" name="company_name" data-label="Company / Organization Name" minlength="2" maxlength="150" autocomplete="organization" placeholder="Company name (optional)" aria-describedby="inquiryCompanyHelp">
                    <small id="inquiryCompanyHelp" class="field-help">Leave blank if you are an individual client.</small>
                    <small class="field-error"></small>
                </label>

                <label>
                    <span>Contact Number <b class="required-mark">*</b></span>
                    <span class="inquiry-validation-control">
                        <input type="tel" class="js-inquiry-contact" name="contact_no" data-label="Contact Number" data-persistent-valid-check required maxlength="11" inputmode="numeric" autocomplete="tel" placeholder="09XXXXXXXXX">
                        <span class="inquiry-validation-check" aria-hidden="true"></span>
                    </span>
                    <small class="field-error"></small>
                </label>

                <div class="inquiry-email-field">
                    <label for="inquiryEmail"><span>Email Address <b class="required-mark">*</b></span></label>
                    <div class="inquiry-email-control">
                        <input id="inquiryEmail" type="email" name="email" data-label="Email Address" required autocomplete="email" aria-describedby="inquiryEmailError">
                        <span class="inquiry-email-verify-row">
                            <button type="button" class="inquiry-email-verify-button shared-email-verify-button js-inquiry-email-verify" disabled>Verify Email</button>
                        </span>
                    </div>
                    <small class="inquiry-email-verify-status js-inquiry-email-status" aria-live="polite" hidden></small>
                    <small id="inquiryEmailError" class="field-error" aria-live="polite"></small>
                </div>
            </div>
            <p class="inquiry-contact-feedback" data-inquiry-contact-feedback aria-live="polite"></p>

            <div class="inquiry-grid">
                <div class="inquiry-service-stack">
                <label>
                    <span>Service Category <b class="required-mark">*</b></span>
                    <select name="service_category" data-label="Service Category" required>
                        <option value="" selected disabled>Select service</option>
                        <?php foreach (inquiry_service_categories('Other / Not sure yet') as $service): ?>
                            <option value="<?php echo htmlspecialchars($service, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($service === 'Other / Not sure yet' ? 'Other Service' : $service, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="field-error"></small>
                </label>

                <label class="other-service-field is-hidden">
                    <span>Other Service Details <b class="required-mark">*</b></span>
                    <input type="text" name="other_service_details" data-label="Other Service Details" maxlength="250" placeholder="Briefly describe the service needed" disabled>
                    <small class="field-error"></small>
                </label>
                </div>

                <label>
                    <span>Estimated Budget <small>(Optional)</small></span>
                    <select name="estimated_budget" data-label="Estimated Budget">
                        <option value="" selected disabled>Select budget range</option>
                        <?php foreach (inquiry_budget_options() as $budgetValue => $budgetLabel): ?>
                            <option value="<?php echo htmlspecialchars($budgetValue, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($budgetLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="field-help">This is only a guide. The final cost may change after inspection.</small>
                    <small class="field-error"></small>
                </label>

            </div>

            <div class="inquiry-grid">
                <label class="inquiry-location-field">
                    <span class="inquiry-location-label">
                        <span>Region <b class="required-mark">*</b></span>
                        <small>Luzon locations only</small>
                    </span>
                    <span class="inquiry-combobox" data-combobox>
                        <input class="js-inquiry-region" name="region" data-label="Region" required placeholder="Select a Luzon region" autocomplete="off" data-combobox-input>
                        <button class="inquiry-combobox-button" type="button" aria-label="Show region options" data-combobox-toggle></button>
                        <span class="inquiry-combobox-list" data-combobox-list></span>
                    </span>
                    <small class="field-error"></small>
                </label>

                <label class="inquiry-location-field">
                    <span>Province / Area <b class="required-mark">*</b></span>
                    <span class="inquiry-combobox" data-combobox>
                        <input class="js-inquiry-area" name="location_area" data-label="Province / Area" required placeholder="Select region first" autocomplete="off" disabled data-combobox-input>
                        <button class="inquiry-combobox-button" type="button" aria-label="Show province or area options" data-combobox-toggle></button>
                        <span class="inquiry-combobox-list" data-combobox-list></span>
                    </span>
                    <input class="js-inquiry-province" type="hidden" name="province">
                    <small class="field-error"></small>
                </label>
            </div>

            <div class="inquiry-grid">
                <label class="inquiry-location-field">
                    <span>City / Municipality <b class="required-mark">*</b></span>
                    <span class="inquiry-combobox" data-combobox>
                        <input class="js-inquiry-city" name="city_municipality" data-label="City / Municipality" required placeholder="Select province / area first" autocomplete="off" disabled data-combobox-input>
                        <button class="inquiry-combobox-button" type="button" aria-label="Show city options" data-combobox-toggle></button>
                        <span class="inquiry-combobox-list" data-combobox-list></span>
                    </span>
                    <small class="field-error"></small>
                </label>

                <label class="inquiry-location-field">
                    <span>Barangay <b class="required-mark">*</b></span>
                    <span class="inquiry-combobox" data-combobox>
                        <input class="js-inquiry-barangay" type="text" name="barangay" data-label="Barangay " required placeholder="Select city first" autocomplete="off" disabled data-combobox-input>
                        <button class="inquiry-combobox-button" type="button" aria-label="Show barangay suggestions" data-combobox-toggle></button>
                        <span class="inquiry-combobox-list" data-combobox-list></span>
                    </span>
                    <small class="field-error"></small>
                </label>
            </div>

            <label>
                <span>Site Address Details <b class="required-mark">*</b></span>
                <textarea class="shared-inquiry-textarea" name="site_address" data-label="Site Address Details" rows="2" required minlength="5" maxlength="500" placeholder="House/building no., street, subdivision or sitio"></textarea>
                <small class="field-error"></small>
            </label>

            <label class="project-description-field">
                <span>Project Description <b class="required-mark">*</b></span>
                <textarea class="shared-inquiry-textarea" name="description" data-label="Project Description" rows="2" required minlength="10" maxlength="2000" placeholder="Equipment, issue, site condition, or project scope"></textarea>
                <small class="field-error"></small>
            </label>

            <label class="preferred-inspection-field">
                <span>Tentative Inspection Date <b class="required-mark">*</b></span>
                <span class="date-input-wrap">
                    <input
                        type="date"
                        class="js-inspection-date"
                        name="preferred_inspection_date"
                        data-label="Tentative Inspection Date"
                        required
                        min="<?php echo htmlspecialchars($preferredInspectionDateRange['min'], ENT_QUOTES, 'UTF-8'); ?>"
                        max="<?php echo htmlspecialchars($preferredInspectionDateRange['max'], ENT_QUOTES, 'UTF-8'); ?>"
                        aria-describedby="preferredInspectionDateHelp"
                    >
                    <button class="date-picker-button js-date-picker-button" type="button" aria-label="Open preferred inspection calendar">&#128197;</button>
                </span>
                <small id="preferredInspectionDateHelp" class="field-help">Before 5:00 PM, today is allowed. From 5:00 PM, choose tomorrow onward. Select a date within 30 days.</small>
                <small class="field-error"></small>
            </label>

            <p class="inquiry-form-message js-inquiry-message" aria-live="polite"></p>
            <div class="inquiry-modal-actions">
                <button class="consult-close inquiry-clear-button shared-clear-action js-clear-inquiry-draft" type="button" disabled>Clear form</button>
                <span class="inquiry-modal-primary-actions">
                    <button id="closeInquiryModal" class="consult-close" type="button">Cancel</button>
                    <button type="submit" class="btn btn-primary inquiry-submit shared-ready-submit" disabled>Submit Inquiry</button>
                </span>
            </div>
        </form>
    </div>
</div>
<div class="email-otp-modal" data-inquiry-otp-modal aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="inquiryOtpTitle">
    <div class="email-otp-dialog">
        <div class="js-inquiry-otp-content">
            <button class="email-otp-close js-inquiry-otp-close" type="button" aria-label="Close email verification">&times;</button>
            <h3 class="email-otp-title" id="inquiryOtpTitle">Verify Client Email</h3>
            <p class="email-otp-text">Enter the 6-digit code sent to <strong class="email-otp-email js-inquiry-otp-email"></strong>.</p>
            <label class="email-otp-label" for="inquiryOtpCode">Verification Code</label>
            <input id="inquiryOtpCode" class="email-otp-input js-inquiry-otp-code" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="000000">
            <p class="email-otp-message js-inquiry-otp-message" aria-live="polite"></p>
            <p class="email-otp-timer js-inquiry-otp-timer">Code expires in 03:00</p>
            <p class="email-otp-help">Check Spam or Junk if you did not get the code.</p>
            <div class="email-otp-actions">
                <button class="email-otp-resend js-inquiry-otp-resend" type="button">Resend Code</button>
                <button class="btn btn-primary js-inquiry-otp-confirm" type="button" disabled>Verify Code</button>
            </div>
        </div>
    </div>
</div>
    <script>
        window.edgeServiceHierarchy = <?php echo json_encode($serviceHierarchy, JSON_UNESCAPED_SLASHES); ?>;
        window.edgeServiceBarangays = <?php echo json_encode($serviceBarangays, JSON_UNESCAPED_SLASHES); ?>;
        window.edgeInquiryStatus = <?php echo json_encode((string)($_GET['inquiry'] ?? ''), JSON_UNESCAPED_SLASHES); ?>;
    </script>
    <script src="../js/public-confirmation.js" defer></script>
    <script src="/codesamplecaps/SHARED/action-loading/js/action-loading.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/action-loading/js/action-loading.js') ?: 1)); ?>" defer></script>
    <script src="/codesamplecaps/SHARED/email-verification/js/email-verification.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/email-verification/js/email-verification.js') ?: 1)); ?>" defer></script>
    <script src="/codesamplecaps/SHARED/location-picker/js/location-selection.js?v=20261125-1" defer></script>
    <script src="/codesamplecaps/SHARED/form-validation/js/validation-timing.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/form-validation/js/validation-timing.js') ?: 1)); ?>" defer></script>
    <script src="/codesamplecaps/SHARED/form-validation/js/inquiry-name-parts.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/form-validation/js/inquiry-name-parts.js') ?: 1)); ?>" defer></script>
    <script src="/codesamplecaps/SHARED/form-validation/js/first-invalid-focus.js?v=20261125-1" defer></script>
    <script src="/codesamplecaps/SHARED/form-navigation/js/scroll-reset.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/form-navigation/js/scroll-reset.js') ?: 1)); ?>" defer></script>
    <script src="/codesamplecaps/SHARED/form-validation/js/inspection-date.js?v=<?php echo rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/form-validation/js/inspection-date.js') ?: 1)); ?>" defer></script>
    <script src="../js/index.js?v=<?php echo rawurlencode($inquiryFormScriptVersion); ?>" defer></script>

</body>

</html>
