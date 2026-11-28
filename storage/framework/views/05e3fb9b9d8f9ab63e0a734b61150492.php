<?php $__env->startSection('title', $title); ?>

<?php $__env->startPush('head'); ?>
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v=<?php echo e($assetVersion); ?>">
    <script src="/marketplace-assets/guest.js?v=<?php echo e($assetVersion); ?>" defer></script>
<?php $__env->stopPush(); ?>

<?php $__env->startSection('content'); ?>
<main id="main" class="co" tabindex="-1">
    <div class="wrap co-narrow">
        <form class="co-panel" id="lk-form" novalidate data-api="<?php echo e($apiBase); ?>">
            <h1 class="co-title">আপনার টিকিট খুঁজুন</h1>
            <p class="co-lede">অ্যাকাউন্ট ছাড়া কিনেছেন? অর্ডার কোড আর কেনার সময় দেওয়া ইমেইল ঠিকানা লিখুন।</p>
            <label class="co-field">অর্ডার কোড
                <input id="lk-code" name="public_code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false"
                       maxlength="20" placeholder="OR-XXXXXXXXXX" value="<?php echo e($code); ?>" required>
                <span class="co-error" data-error="public_code" hidden></span>
            </label>
            <label class="co-field">ইমেইল
                <input id="lk-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="255" placeholder="you@example.com" required>
                <span class="co-error" data-error="email" hidden></span>
            </label>
            <p class="co-alert" id="lk-alert" role="alert" hidden></p>
            <button class="btn btn--primary co-submit" id="lk-submit" type="submit">টিকিট দেখান</button>
            <noscript><p class="co-alert">টিকিট খুঁজতে এই পাতায় JavaScript চালু থাকা দরকার।</p></noscript>
        </form>

        <section class="co-panel" id="lk-result" tabindex="-1" aria-live="polite" hidden>
            <h2 id="lk-event"></h2>
            <p class="co-lede" id="lk-when"></p>
            <p class="co-code">অর্ডার কোড <strong id="lk-order"></strong></p>
            <p class="badge" id="lk-status"></p>
            <p class="co-lede" id="lk-text"></p>
            <ul class="co-tickets" id="lk-tickets" hidden></ul>
            <p class="co-note" id="lk-expiry" hidden></p>
        </section>
    </div>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('marketplace.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/marketplace/lookup.blade.php ENDPATH**/ ?>