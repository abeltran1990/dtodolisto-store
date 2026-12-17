<?php
// Version 1.0
if (!defined("_CFG_APPTYPE")) {
    die("Error");
}
?>
<!DOCTYPE html>
<html>
<head>
<title><?=_CFG_NAME;?></title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta property="og:image" content="<?=_CFG_BASE;?>share_image.jpg">
    <meta property="og:image:type" content="image/jpg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <!-- <script src="https://ajax.googleapis.com/ajax/libs/jquery/3.2.1/jquery.min.js"></script> -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@10.1.2/build/styles/default.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@10.2.0/build/styles/github-gist.min.css"> 
    <link rel="stylesheet" href="css/highlight-styles/debrain.css">
    <style>
        @font-face {
            font-family: SabonLTStd-Roman;
            src: url("https://archeio.nyc3.digitaloceanspaces.com/sdk/common/fonts/sabonltstd-roman.otf") format("embedded-opentype");
            font-weight: 400;
            font-style: normal;
            letter-spacing:10px;display:auto}

        @font-face {
            font-family: BebasNeueBold;
            src: url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueBold.eot#iefix) format("embedded-opentype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueBold.woff) format("woff"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueBold.ttf) format("truetype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueBold.svg#BebasNeueBold) format("svg");
            font-weight: 400;
            font-style: normal;
            display:auto}

        @font-face {
            font-family: BebasNeueRegular;
            src: url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueRegular.eot#iefix) format("embedded-opentype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueRegular.woff) format("woff"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueRegular.ttf) format("truetype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/BebasNeueRegular.svg#BebasNeueRegular) format("svg");
            font-weight: 400;
            font-style: normal;
            display:auto}

        @font-face {
            font-family: AkzidenzGroteskCE-Roman;
            src: url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/AkzidenzGroteskCE-Roman.eot#iefix) format("embedded-opentype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/AkzidenzGroteskCE-Roman.woff) format("woff"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/AkzidenzGroteskCE-Roman.ttf) format("truetype"),url(https://nyc3.digitaloceanspaces.com/archeio/sdk/common/fonts/AkzidenzGroteskCE-Roman.svg#AkzidenzGroteskCE-Roman) format("svg");
            font-weight: 400;
            font-style: normal;
            display:auto}

        #dbr-instructions {
            background-color: #ffffff;
        }
        .dbr-row {
            border-bottom: 2px dashed #eee;
        }
        .dbr-hero {
            width: 90%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 15px 0 40px;
        }
        .dbr-hero-logo {
            margin: 0;
        }
        .dbr-hero-logo img {
            width: auto;
            height: 70px;
        }
        .dbr-hero-title {
            font-family: SabonLTStd-Roman;
            color: #000;
            margin-top: 100px;
            font-weight: 700;
            font-size: 48px;
            line-height: 1.2;
            text-align: left;
            padding-bottom: 5px;
        }
        .dbr-hero-subtitle {
            font-family: BebasNeueBold;
            font-size: 20px;
            color: #444;
            line-height: 1.2;
            text-align: left;
        }
        .dbr-body {
            width: 90%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 16px;
        }
        .dbr-title {
            font-family: BebasNeueBold;
            font-size: 20px;
            color: #444;
            font-weight: 700;
            line-height: 1.2;
            text-align: left;
            padding: 30px 0 10px;
        }
        .dbr-text {
            font-family: sans-serif;
            font-size: 18px;
            line-height: 1.2;
            text-align: left;
            color: #444;
            padding: 0 0 10px;
        }
        .dbr-code {
            font-family: SFMono-Regular,Consolas,Liberation Mono,Menlo,monospace;
            background: #ffffff;
            display: block;
            overflow-x: auto;
            font-size: 12px;
            color: #333;
            text-align: left;
            direction: ltr;
            margin-bottom: 1em;
            border: 1px solid;
            border-color: #ddd #ddd #ccc;
            border-radius: 6px;
            padding: 20px;
        }
    </style>
    <script src="https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@10.1.2/build/highlight.min.js"></script>
</head>
<body style="background-color:#ffffff;">
    <div id="dbr-instructions">
        <div class="dbr-row">
            <div class="dbr-hero">
                <div class="dbr-hero-logo"><img alt="Landing page test" src="https://archeio2.nyc3.digitaloceanspaces.com/sdk/common/logos/debrain-logo-animated.gif"/></div>
                <div class="dbr-hero-title"><?=_CFG_NAME;?></div>
                <div class="dbr-hero-subtitle">Landing page test</div>
            </div>
        </div>
        <div class="dbr-body">
            <div class="dbr-title">
                All is well!
            </div>
        </div>
    </div>
</body>
</html>