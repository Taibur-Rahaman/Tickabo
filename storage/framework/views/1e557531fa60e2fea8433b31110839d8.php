<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#FFFFFF">
    <title><?php echo $__env->yieldContent('title', 'Tickabo: বাংলাদেশের ইভেন্টের টিকিট'); ?></title>
    <meta name="description" content="বাংলাদেশের ইভেন্ট, তারিখ ধরে: কোথায়, কখন, টিকিট আছে কি না আর দাম কত থেকে শুরু। পছন্দের ইভেন্ট নিজের ক্যালেন্ডারে রাখুন।">
    <?php if(! empty($demo)): ?>
        <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
    <link rel="icon" type="image/svg+xml" href="/marketplace-assets/icon.svg">
    
    <link rel="preload" href="/marketplace-assets/fonts/hind-siliguri-bengali-700-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/marketplace-assets/site.css?v=<?php echo e($assetVersion); ?>">
    <script src="/marketplace-assets/site.js?v=<?php echo e($assetVersion); ?>" defer></script>
</head>
<body>
<a class="skip" href="#events">ইভেন্টের তালিকায় যান</a>

<?php if(! empty($demo)): ?>
    <div class="sample-banner" role="note">
        <p><strong>নমুনা প্রিভিউ:</strong> এই পাতার ইভেন্টগুলো ডিজাইন দেখানোর জন্য, আসল নয়; টিকিট কেনা আর সাইন আপ এখানে চালু নেই।
            <span lang="en">Sample preview: these events are not real.</span></p>
    </div>
<?php endif; ?>

<header class="nav">
    <div class="nav-in">
        <a class="brand" href="<?php echo e($homeUrl); ?>" aria-label="Tickabo, প্রথম পাতা">
            <span class="brand-latin">Tickabo</span>
            <span class="brand-bn">টিকাবো</span>
        </a>
        <nav class="nav-links" aria-label="প্রধান মেনু">
            <a href="#events">ইভেন্ট</a>
            <a href="#calendar">ক্যালেন্ডার</a>
            <a href="#organizer">আয়োজক হোন</a>
            <a href="#faq">প্রশ্ন</a>
        </nav>
        <form class="nav-search" action="/" method="get" role="search">
            <?php if(! empty($demo)): ?><input type="hidden" name="preview" value="demo"><?php endif; ?>
            <label class="visually-hidden" for="nav-q">ইভেন্ট খুঁজুন</label>
            <input id="nav-q" name="q" type="search" value="<?php echo e($q); ?>" placeholder="ইভেন্ট খুঁজুন" autocomplete="off" data-search>
            <kbd aria-hidden="true">/</kbd>
        </form>
        <a class="btn btn--black btn--sm" href="#events">টিকিট দেখুন</a>
    </div>
</header>

<?php echo $__env->yieldContent('content'); ?>

<footer class="foot">
    <div class="foot-in">
        <p class="foot-brand">Tickabo</p>
        <nav class="foot-links" aria-label="ফুটার">
            <a href="#events">ইভেন্ট</a>
            <a href="#calendar">ক্যালেন্ডার</a>
            <a href="#organizer">আয়োজক হোন</a>
            <a href="#faq">প্রশ্ন</a>
        </nav>
        <p class="foot-small">© <?php echo e(\App\Modules\Marketplace\Support\Bangla::digits(now()->year)); ?> Tickabo। বাংলাদেশের ইভেন্টের টিকিট।</p>
    </div>
</footer>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/m22v3-fresh/resources/views/marketplace/layout.blade.php ENDPATH**/ ?>